<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Shared;

use Closure;
use Generator;
use GruffPhp\Engine\Cache\ResultCache;
use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Engine\Source\SourceFile;
use GruffPhp\Rules\Security\ComposerManifest;
use GruffPhp\Support\PathHelper;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Property;
use WeakMap;

/**
 * Reads what a class inherits, so a rule does not ask a child to change what its parent or interface decides.
 * PHP refuses a child that closes an inherited public property. Renaming an inherited parameter breaks calls that name it.
 *
 * Parents come from the scanned file, from the folders Composer maps to their namespace, or from a WordPress-style file name.
 * No project code is loaded or run.
 *
 * @phpstan-type Declaration array{parents: list<string>, properties: array<string, true>, parameters: array<string, list<string>>}
 */
final class ParentDeclarations
{
    /** Reuse the parser across parent files without retaining a released analysis unit. */
    private static ?PhpFileParser $parser = null;

    /** @var array<string, array{digest: string|null, declarations: array<string, Declaration>}> - Files looked at so far, by path. A missing file has no digest. */
    private array $files = [];

    /** @var array<string, list<string>>|null - Folders by namespace prefix, longest prefix first; null until first needed. */
    private ?array $foldersByPrefix = null;

    /** @var array<string, true>|null - Base membership, read once only when a scoped snapshot lacks a live project parent. */
    private ?array $trackedPaths = null;

    /** @var array<string, string|null> - Digests of the files that answered since the last call to takeFilesUsed(), by path. */
    private array $filesUsed = [];

    /** @var WeakMap<AnalysisUnit, array<string, Declaration>> - Declarations of a scanned file, kept while its unit is in memory. */
    private WeakMap $scanned;

    /**
     * Starts with nothing read, so a scan that never needs a parent pays nothing.
     *
     * @param string      $projectRoot - Directory whose composer.json maps namespaces to folders.
     * @param string|null $olderCopy   - Snapshot of the project whose files win over the project's own, for the base side of a branch review.
     * @param (Closure(): array<string, true>)|null $readTrackedPaths - Base membership for a scoped snapshot. A full snapshot needs no live project fallback.
     */
    public function __construct(
        private readonly string $projectRoot,
        private readonly ?string $olderCopy = null,
        private readonly ?Closure $readTrackedPaths = null,
    ) {
        $this->scanned = new WeakMap();
    }

    /**
     * Collects the public properties that a class's parents, and the traits those parents use, keep writable from outside.
     *
     * @param AnalysisUnit $analysisUnit - File that declares the class, searched first for its parents.
     * @param Class_       $class        - Class whose own declarations are left out.
     *
     * @return array<string, true> - Property names without the dollar sign; parents that cannot be found add nothing.
     */
    public function publicProperties(AnalysisUnit $analysisUnit, Class_ $class): array
    {
        $names = [];

        foreach ($this->ancestors($analysisUnit, $class) as $declaration) {
            $names += $declaration['properties'];
        }

        return $names;
    }

    /**
     * Reports whether a parent or interface declares a method with a parameter of this name.
     *
     * @param AnalysisUnit $analysisUnit  - File that declares the class, searched first for its parents.
     * @param ClassLike    $classLike     - Class, enum or interface that declares the method again.
     * @param string       $methodName    - Method name in any letter case.
     * @param string       $parameterName - Parameter name without the dollar sign.
     *
     * @return bool - False as well when the parent cannot be found.
     */
    public function hasParameter(AnalysisUnit $analysisUnit, ClassLike $classLike, string $methodName, string $parameterName): bool
    {
        foreach ($this->ancestors($analysisUnit, $classLike) as $declaration) {
            if (in_array($parameterName, $declaration['parameters'][strtolower($methodName)] ?? [], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Hands over the files that the last scanned file's answers came from, so its cached findings can be checked against them.
     *
     * @return array<string, string|null> - Digests by absolute path. A place where no file was found has none, because one could appear there.
     */
    public function takeFilesUsed(): array
    {
        $filesUsed       = $this->filesUsed;
        $this->filesUsed = [];

        return $filesUsed;
    }

    /**
     * Walks through everything a class builds on, nearest first.
     *
     * @param AnalysisUnit $analysisUnit - File that declares the class, searched first for each parent.
     * @param ClassLike    $classLike    - Declaration to start from, which is not returned itself.
     *
     * @return Generator<Declaration> - Parent classes, interfaces, and the traits those use. Unknown ones are skipped.
     */
    private function ancestors(AnalysisUnit $analysisUnit, ClassLike $classLike): Generator
    {
        $pending   = self::parentNames($classLike);
        $directory = $this->directoryOf($analysisUnit);
        $local     = [];
        $seen      = [];
        if ($pending !== []) {
            // Every class and parameter of a file asks here, so a file with hundreds of classes is summarised only once.
            $local = $this->scanned[$analysisUnit] ??= self::declarations(NodeIndex::nodesOf($analysisUnit, ClassLike::class));
        }

        while ($pending !== []) {
            $className = array_shift($pending);
            $key       = strtolower($className);
            // Two interfaces can share a parent, and broken code can name a class as its own ancestor.
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key]  = true;
            $declaration = $local[$key] ?? $this->declarationElsewhere($className, $directory);
            if ($declaration !== null) {
                array_push($pending, ...$declaration['parents']);
                yield $declaration;
            }
        }
    }

    /**
     * Returns the project folder of a scanned file.
     * A branch review also scans an older copy of the project in a temporary folder. The search for parents starts from the project's
     * folder for both, and declarationElsewhere() then prefers the copy, which may lack a parent that did not change.
     *
     * @param AnalysisUnit $analysisUnit - Scanned file, from the project or from the older copy.
     *
     * @return string - Absolute folder.
     */
    private function directoryOf(AnalysisUnit $analysisUnit): string
    {
        $path = $analysisUnit->file->displayPath;

        return dirname(PathHelper::isAbsolute($path) ? $path : $this->projectRoot . '/' . $path);
    }

    /**
     * Finds a class in the files where its project would keep it.
     *
     * @param string $className - Fully qualified name in its written case, because file systems can be case-sensitive.
     * @param string $directory - Folder of the scanned file.
     *
     * @return Declaration|null - What the class declares, or null when none of those files has it.
     */
    private function declarationElsewhere(string $className, string $directory): ?array
    {
        foreach (array_map($this->pathInOlderCopy(...), $this->candidatePaths($className, $directory)) as $path) {
            if (!isset($this->files[$path])) {
                $digest             = ResultCache::fileDigest($path);
                $this->files[$path] = [
                    'digest'       => $digest,
                    'declarations' => $digest === null ? [] : self::parse($path),
                ];
            }
            $this->filesUsed[$path] = $this->files[$path]['digest'];
            $declaration            = $this->files[$path]['declarations'][strtolower($className)] ?? null;
            if ($declaration !== null) {
                return $declaration;
            }
        }

        return null;
    }

    /**
     * Prefers the older copy of a file, so the base side of a review sees the parent as it was.
     *
     * @param string $path - Absolute path below the project.
     *
     * @return string - Historical path unless the missing file is a tracked, unchanged parent or an installed dependency.
     */
    private function pathInOlderCopy(string $path): string
    {
        if ($this->olderCopy === null || !str_starts_with($path, $this->projectRoot . '/')) {
            return $path;
        }

        $relative = PathHelper::normalizeRelative(substr($path, strlen($this->projectRoot) + 1));
        $older    = $this->olderCopy . '/' . $relative;
        if (is_file($older) || is_link($older) || !is_file($path)) {
            return $older;
        }
        if (str_starts_with($path, $this->projectRoot . '/vendor/composer/')) {
            return $path;
        }
        $this->trackedPaths ??= $this->readTrackedPaths === null ? [] : ($this->readTrackedPaths)();
        return isset($this->trackedPaths[$relative]) ? $path : $older;
    }

    /**
     * Lists the files that could declare a class, most likely first.
     *
     * @param string $className - Fully qualified class name.
     * @param string $directory - Folder of the scanned file.
     *
     * @return list<string> - Absolute paths, which may not exist.
     */
    private function candidatePaths(string $className, string $directory): array
    {
        $paths = [];

        foreach ($this->foldersByPrefix ??= $this->readFolders() as $prefix => $folders) {
            if (str_starts_with($className, $prefix)) {
                $relativePath = str_replace('\\', '/', substr($className, strlen($prefix))) . '.php';
                array_push($paths, ...array_map(static fn (string $folder): string => $folder . '/' . $relativePath, $folders));
            }
        }

        // WordPress maps no namespaces. It keeps `WP_Upgrader` in `class-wp-upgrader.php`, beside its children or one folder up.
        $fileName = 'class-' . strtolower(str_replace('_', '-', $className)) . '.php';

        return [...$paths, $directory . '/' . $fileName, dirname($directory) . '/' . $fileName];
    }

    /**
     * Reads the namespace folders of the project and of its installed packages.
     *
     * @return array<string, list<string>> - Absolute folders by prefix, longest prefix first as Composer resolves them.
     */
    private function readFolders(): array
    {
        $vendor    = $this->projectRoot . '/vendor/composer';
        $installed = ComposerManifest::read($vendor . '/installed.json')['packages'] ?? [];
        $manifestRoot = $this->olderCopy ?? $this->projectRoot;
        $manifests = [[$this->projectRoot, ComposerManifest::read($manifestRoot . '/' . ComposerManifest::FILENAME)]];

        foreach (is_array($installed) ? $installed : [] as $package) {
            if (is_array($package) && is_string($package['install-path'] ?? null)) {
                $manifests[] = [$vendor . '/' . $package['install-path'], $package];
            }
        }

        $foldersByPrefix = [];
        foreach ($manifests as [$directory, $manifest]) {
            foreach (self::namespaceFolders($manifest) as $prefix => $folder) {
                $foldersByPrefix[$prefix][] = rtrim($directory . '/' . $folder, '/');
            }
        }
        uksort($foldersByPrefix, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));

        return $foldersByPrefix;
    }

    /**
     * Lists the folders that one manifest maps to namespaces.
     *
     * @param array<mixed> $manifest - Decoded composer.json, or one package of installed.json.
     *
     * @return iterable<string, string> - Relative folders by prefix; a prefix comes back once for each of its folders.
     */
    private static function namespaceFolders(array $manifest): iterable
    {
        foreach (['autoload', 'autoload-dev'] as $section) {
            $psr4 = is_array($manifest[$section] ?? null) ? $manifest[$section]['psr-4'] ?? [] : [];
            // A list of folders without namespaces is a mistake in the manifest. Its keys are numbers, which no class name can start with.
            foreach (array_filter(is_array($psr4) ? $psr4 : [], is_string(...), ARRAY_FILTER_USE_KEY) as $prefix => $folders) {
                foreach (is_array($folders) ? $folders : [$folders] as $folder) {
                    yield $prefix => is_string($folder) ? $folder : '';
                }
            }
        }
    }

    /**
     * Parses a parent's file and keeps only what the lookup needs.
     *
     * @param string $path - Absolute path of a readable PHP file.
     *
     * @return array<string, Declaration> - Declarations by lowercase class name; empty when the scan would refuse the file as well.
     */
    private static function parse(string $path): array
    {
        // The scan's own parser copes with files that are broken, too big or nested too deeply. Such a parent stays unknown.
        self::$parser ??= new PhpFileParser();
        $analysisUnit = self::$parser->parse(new SourceFile($path, $path), [
            'enabled'  => true,
            'maxLines' => AnalysisConfig::DEFAULT_DEEP_SCAN_MAX_LINES,
            'maxBytes' => AnalysisConfig::DEFAULT_DEEP_SCAN_MAX_BYTES,
            'override' => 'default',
        ]);

        $declarations = self::declarations(NodeIndex::nodesOf($analysisUnit, ClassLike::class));
        // Nodes and their parents refer to each other, so the tree would otherwise wait for PHP's cycle collector.
        $analysisUnit->release();

        return $declarations;
    }

    /**
     * Summarises class-likes by their parents and by what a child must keep as it is.
     *
     * @param array<ClassLike> $classLikes - Declarations with resolved names.
     *
     * @return array<string, Declaration> - Summaries by lowercase qualified name; anonymous classes are left out.
     */
    private static function declarations(array $classLikes): array
    {
        $declarations = [];

        foreach ($classLikes as $classLike) {
            if (!isset($classLike->namespacedName)) {
                continue;
            }

            $parents = self::parentNames($classLike);
            foreach ($classLike->getTraitUses() as $traitUse) {
                array_push($parents, ...array_values(array_map(self::resolvedName(...), $traitUse->traits)));
            }

            $parameters = [];
            foreach ($classLike->getMethods() as $method) {
                // A child never overrides a private method, so its parameter names bind nobody.
                if (!$method->isPrivate()) {
                    $parameters[$method->name->toLowerString()] = array_map(self::parameterName(...), array_values($method->params));
                }
            }

            $declarations[$classLike->namespacedName->toLowerString()] = [
                'parents'    => $parents,
                'properties' => self::declaredPublicProperties($classLike),
                'parameters' => $parameters,
            ];
        }

        return $declarations;
    }

    /**
     * Lists the public properties of one class-like that a child must keep writable, including promoted constructor parameters.
     *
     * @param ClassLike $classLike - Declaration to read.
     *
     * @return array<string, true> - Property names without the dollar sign.
     */
    private static function declaredPublicProperties(ClassLike $classLike): array
    {
        $names = [];

        foreach ($classLike->getProperties() as $property) {
            foreach (self::mustStayWritable($property) ? $property->props : [] as $declared) {
                $names[$declared->name->toString()] = true;
            }
        }
        foreach ($classLike->getMethod('__construct')->params ?? [] as $parameter) {
            if ($parameter->isPromoted() && self::mustStayWritable($parameter)) {
                $names[self::parameterName($parameter)] = true;
            }
        }

        return $names;
    }

    /**
     * Reports whether PHP makes a child leave this property open to writes from outside.
     *
     * @param Property|Param $declaration - Declared property or promoted parameter of the parent.
     *
     * @return bool - False for `public protected(set)`, and for a property that an interface only wants to read, as in `{ get; }`.
     */
    private static function mustStayWritable(Property|Param $declaration): bool
    {
        $hooks      = array_map(static fn (PropertyHook $hook): string => $hook->name->toLowerString(), $declaration->hooks);
        $isReadOnly = $hooks === ['get'] && $declaration->hooks[0]->body === null;

        return $declaration->isPublic() && !$declaration->isPrivateSet() && !$declaration->isProtectedSet() && !$isReadOnly;
    }

    /**
     * Lists the classes and interfaces that a declaration names after `extends` and `implements`.
     *
     * @param ClassLike $classLike - Declaration to read.
     *
     * @return list<string> - Fully qualified names; traits have none.
     */
    private static function parentNames(ClassLike $classLike): array
    {
        $parents = match (true) {
            $classLike instanceof Class_     => [$classLike->extends, ...$classLike->implements],
            $classLike instanceof Interface_ => $classLike->extends,
            $classLike instanceof Enum_      => $classLike->implements,
            default                          => [],
        };

        return array_values(array_map(self::resolvedName(...), array_filter($parents)));
    }

    /**
     * Returns the name of a parameter.
     *
     * @param Param $parameter - Declared parameter.
     *
     * @return string - Name without the dollar sign; empty for code that does not parse cleanly.
     */
    private static function parameterName(Param $parameter): string
    {
        return $parameter->var instanceof Variable && is_string($parameter->var->name) ? $parameter->var->name : '';
    }

    /**
     * Returns the qualified name behind a class reference.
     *
     * @param Name $name - Reference as written, carrying the parser's resolved name.
     *
     * @return string - Fully qualified name without a leading separator, in its written case.
     */
    private static function resolvedName(Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');

        return ($resolved instanceof Name ? $resolved : $name)->toString();
    }
}

<?php

declare(strict_types=1);

namespace GruffPhp\Engine\Source;

use DomainException;
use FilesystemIterator;
use GruffPhp\Engine\Cache\ResultCache;
use GruffPhp\Support\PathHelper;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;

/**
 * Selects PHP and text files for analysis using Git's file list or a filesystem walk.
 * An explicit file can bypass Git's ignore rules. Configured ignores and VCS exclusions still apply.
 * Results list each canonical file once and report missing and ignored inputs separately.
 * A link to a file outside the project, or a changed link in a diff scan, is left out and named, because reading it would report on its target.
 */
final readonly class SourceDiscovery
{
    /**
     * File extension treated as PHP source.
     */
    private const PHP_EXTENSION = 'php';

    /** @var list<string> */
    private const TEXT_EXTENSIONS = [
        'conf',
        'config',
        'env',
        'ini',
        'json',
        'md',
        'neon',
        'sh',
        'toml',
        'xml',
        'yaml',
        'yml',
    ];

    /** @var list<string> */
    private const TEXT_FILENAMES = [
        '.editorconfig',
        '.gitattributes',
        '.gitignore',
    ];

    /**
     * Applies the same path rules as check-ignore.
     */
    private PathIgnoreResolver $ignoreResolver;

    /** @var array<string, true>|null - Diff destinations keyed by their project-relative names. */
    private ?array $changed;

    /**
     * Uses the same project root for file discovery and ignore decisions.
     *
     * @param string $projectRoot - Project root used to resolve requested paths.
     * @param list<string>|null $changedFiles - Null leaves discovery unrestricted. An empty list selects no files.
     */
    public function __construct(private string $projectRoot, ?array $changedFiles = null)
    {
        $this->changed = $changedFiles === null ? null : array_fill_keys($changedFiles, true);
        $this->ignoreResolver = new PathIgnoreResolver($projectRoot);
    }

    /**
     * Tries Git first for directory scans. With --include-ignored, the scan walks the filesystem directly.
     *
     * @param list<string> $paths                    - Requested paths. An empty list starts at the project root, still subject to the diff filter.
     * @param bool         $shouldIncludeIgnored     - Skip Git and built-in exclusions except VCS internals. Configured ignores still apply.
     * @param list<string> $configuredIgnorePatterns - Globs from paths.ignore.
     *
     * @return SourceDiscoveryResult - Sorted files, missing inputs and ignores, or a path error with no partial results.
     */
    public function discover(array $paths, bool $shouldIncludeIgnored = false, array $configuredIgnorePatterns = []): SourceDiscoveryResult
    {
        try {
            return $this->discoverPaths($paths, $shouldIncludeIgnored, $configuredIgnorePatterns);
        } catch (DomainException $error) {
            // A path that resolves outside the project or aliases another name would make the report unreliable.
            return new SourceDiscoveryResult([], [], [], pathError: $error->getMessage());
        }
    }

    /**
     * Prepares a diff's changed files for use as scan operands. Nobody typed these names, so an excluded file must not stop the scan
     * just because a report cannot show its name. Other names stay, so discovery can still refuse a source it would read.
     *
     * @param list<string> $changedFiles - Project-relative names from the diff.
     * @param list<string> $configuredIgnorePatterns - Globs from paths.ignore.
     *
     * @return list<string> - The same names in the same order, without excluded names that have no portable form.
     */
    public function operandsFromDiff(array $changedFiles, array $configuredIgnorePatterns): array
    {
        return array_values(array_filter(
            $changedFiles,
            fn(string $file): bool => $this->portablePathError($file, $file) === null
                || !$this->ignoreResolver->decide($file, $this->projectRoot . '/' . $file, $configuredIgnorePatterns, false, true)->ignored,
        ));
    }

    /**
     * Collect files without merging distinct native names into a single report path.
     *
     * @param list<string> $paths - Requested files or directories.
     * @param bool $shouldIncludeIgnored - Whether to bypass optional ignores.
     * @param list<string> $configuredIgnorePatterns - Project exclusions.
     *
     * @return SourceDiscoveryResult - Files and diagnostics from Git or the filesystem.
     * @throws DomainException - When a source name cannot be represented in reports.
     */
    private function discoverPaths(array $paths, bool $shouldIncludeIgnored, array $configuredIgnorePatterns): SourceDiscoveryResult
    {
        $requestedPaths = $paths === [] ? ['.'] : $paths;

        // Empty patches require no directory walk or Git process. Missing explicit operands still invalidate the run.
        if ($this->changed === []) {
            $missing = array_filter($paths, fn(string $path): bool => !file_exists($this->absolutePath($path)));
            sort($missing, SORT_STRING);

            return new SourceDiscoveryResult([], $missing, []);
        }

        if (!$shouldIncludeIgnored) {
            $gitResult = $this->discoverGitVisible($requestedPaths, $configuredIgnorePatterns);
            // An empty Git result is final. Walking the directory again could include files Git ignored.
            if ($gitResult instanceof SourceDiscoveryResult) {
                return $gitResult;
            }
        }

        $files          = [];
        $missingPaths   = [];
        $ignoredDetails = [];
        $skippedLinks   = [];


        foreach ($requestedPaths as $path) {
            $this->collectPath(
                path:                     $path,
                shouldIncludeIgnored:     $shouldIncludeIgnored,
                configuredIgnorePatterns: $configuredIgnorePatterns,
                files:                    $files,
                missingPaths:             $missingPaths,
                ignoredDetails:           $ignoredDetails,
                skippedLinks:             $skippedLinks,
            );
        }

        ksort($files, SORT_STRING);
        sort($missingPaths, SORT_STRING);
        $ignoredDetails = $this->finalizeIgnored($ignoredDetails);

        return new SourceDiscoveryResult(
            files:              array_values($files),
            missingPaths:       $missingPaths,
            ignoredPaths:       $this->pathsFromDetails($ignoredDetails),
            ignoredPathDetails: $ignoredDetails,
            skippedLinks:       $this->finalizeLinks($skippedLinks),
        );
    }

    /**
     * Checks one input during filesystem discovery and records why a missing or ignored path was skipped.
     *
     * @param string                    $path - Requested path to resolve against the project root.
     * @param bool $shouldIncludeIgnored - Bypass built-in exclusions except VCS internals; config ignores still apply.
     * @param list<string>              $configuredIgnorePatterns - Additional ignore patterns from config.
     * @param array<string, SourceFile> $files - Discovered files keyed by canonical path; updated in place.
     * @param list<string>              $missingPaths - Requested paths that do not exist; appended in place.
     * @param list<IgnoredPath>         $ignoredDetails - Ignored-path records; appended in place.
     * @param list<string>              $skippedLinks - Symbolic links left out of the scan; appended in place.
     *
     * @return void - Updates discovered files, missing paths, ignore records and skipped links in place.
     */
    private function collectPath(
        string $path,
        bool   $shouldIncludeIgnored,
        array  $configuredIgnorePatterns,
        array  &$files,
        array  &$missingPaths,
        array  &$ignoredDetails,
        array  &$skippedLinks,
    ): void {
        $absolutePath = $this->absolutePath($path);


        if (!file_exists($absolutePath)) {
            $missingPaths[] = $path;

            return;
        }

        $displayPath    = $this->operandDisplayPath($absolutePath);
        $isExplicitFile = is_file($absolutePath);
        // Naming a link asks about its target, so a changed target is enough.
        if ($isExplicitFile && !$this->isInDiffScope($absolutePath, $displayPath) && !isset($this->changed[$displayPath])) {
            return;
        }
        $decision       = $this->ignoreResolver->decide(
            $displayPath,
            $absolutePath,
            $configuredIgnorePatterns,
            $shouldIncludeIgnored,
            $isExplicitFile,
        );

        if ($decision->ignored) {
            // The user asked for this path by name, so refuse a name the ignored list would have to leave out.
            $this->requirePortablePath($displayPath, $displayPath);
            $ignoredDetails[] = IgnoredPath::from($displayPath, $decision);

            return;
        }


        if (is_file($absolutePath)) {
            $type = self::sourceType($absolutePath);

            if ($type !== null) {
                if ($this->skipsNamedSymlink($absolutePath, $displayPath, $configuredIgnorePatterns, $shouldIncludeIgnored, $skippedLinks)) {
                    return;
                }
                $this->requirePortablePath($absolutePath, $displayPath);
                $canonicalPath = $this->canonicalPath($absolutePath);
                // A link can have another extension, so it must not replace the entry its target already has.
                if (!is_link($absolutePath) || !isset($files[$canonicalPath])) {
                    $files[$canonicalPath] = new SourceFile($canonicalPath, $this->displayPath($absolutePath), $type);
                }
            }

            return;
        }


        if (is_dir($absolutePath)) {

            foreach ($this->walkDirectory($absolutePath, $shouldIncludeIgnored, $configuredIgnorePatterns, $ignoredDetails) as $file) {
                $canonicalPath = $this->canonicalPath($file->getPathname());
                $type          = self::sourceType($canonicalPath);


                if ($type !== null) {
                    if ($this->skipsSymlink($file->getPathname(), $skippedLinks)) {
                        continue;
                    }
                    $displayPath = $this->displayPath($file->getPathname());
                    $this->requirePortablePath($file->getPathname(), $displayPath);
                    $files[$canonicalPath] = new SourceFile($canonicalPath, $displayPath, $type);
                }
            }
        }
    }

    /**
     * Prunes excluded trees before descent. The project's own result cache can appear between otherwise identical scans.
     *
     * @param string            $directory - Existing directory whose tree is recursively scanned.
     * @param bool $shouldIncludeIgnored - Bypass built-in exclusions except VCS internals; config ignores still apply.
     * @param list<string>      $configuredIgnorePatterns - Additional ignore patterns from config.
     * @param list<IgnoredPath> $ignoredDetails - Ignore records discovered while walking; appended in place.
     *
     * @return iterable<SplFileInfo> - Supported regular files outside pruned ignore subtrees.
     */
    private function walkDirectory(
        string $directory,
        bool   $shouldIncludeIgnored,
        array  $configuredIgnorePatterns,
        array  &$ignoredDetails,
    ): iterable {
        $entries         = new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS);
        $filteredEntries = new RecursiveCallbackFilterIterator(
            $entries,
            function (SplFileInfo $file, mixed $key, RecursiveIterator $recursiveIterator) use ($shouldIncludeIgnored, $configuredIgnorePatterns, &$ignoredDetails): bool {
                $path        = $file->getPathname();
                $isDir       = $file->isDir();
                $displayPath = $this->displayPath($path);
                if (!$isDir && !$this->isInDiffScope($path, $displayPath)) {
                    return false;
                }
                $ignorePath  = is_link($path) ? $this->linkAwareDisplayPath($path) : $displayPath;
                $decision    = $this->ignoreResolver->decide($ignorePath, $path, $configuredIgnorePatterns, $shouldIncludeIgnored, false, $isDir);
                // Patterns apply to paths in the project, so an outside target's absolute path must not match one.
                if (!$decision->ignored && $ignorePath !== $displayPath && !$this->isExternalLink($path)) {
                    $decision = $this->ignoreResolver->decide($displayPath, $path, $configuredIgnorePatterns, $shouldIncludeIgnored, false, $isDir);
                }


                if (!$decision->ignored) {

                    return true;
                }

                // Explicit operands were handled by collectPath(). Here the cache is a side effect of a previous scan.
                if ($displayPath === ResultCache::DIRECTORY
                    && $decision->source === PathIgnoreResolver::SOURCE_DEFAULT
                    && $this->containsOnlyCacheEntries($path)) {
                    return false;
                }

                // Report configured exclusions and other skipped directories.
                // For minified files, report only types Gruff would otherwise scan.
                if ($decision->source === PathIgnoreResolver::SOURCE_CONFIG || $isDir || $this->isListedMinifiedFile($decision, $path)) {
                    $ignoredDetails[] = IgnoredPath::from($displayPath, $decision);
                }

                return false;
            },
        );

        $tree = new RecursiveIteratorIterator($filteredEntries, RecursiveIteratorIterator::SELF_FIRST);


        foreach ($tree as $file) {

            if (!$file instanceof SplFileInfo) {
                continue;
            }


            if ($file->isFile() && self::sourceType($file->getPathname()) !== null) {
                yield $file;
            }
        }
    }

    /**
     * A filesystem walk reports one row per skipped directory. Keep that row if the directory holds anything besides Gruff's own files.
     *
     * @param string $directory - Absolute path of the project root's result cache.
     *
     * @return bool - True if the directory is readable, contains only regular cache files or is empty, and has no symbolic links.
     */
    private function containsOnlyCacheEntries(string $directory): bool
    {
        if (is_link($directory)) {
            return false;
        }

        try {
            $entries = new FilesystemIterator($directory);
        } catch (UnexpectedValueException) {
            // If the cache disappeared or became unreadable, keep the directory in the skip report.
            return false;
        }

        while ($entries->valid()) {
            if ($entries->isLink() || !$entries->isFile() || !$this->isResultCacheEntry($entries->getFilename())) {
                return false;
            }
            $entries->next();
        }

        return true;
    }

    /**
     * @param string $name - Filename directly under the project result cache.
     *
     * @return bool - Whether ResultCache uses this name for eviction, its ignore file or per-file findings.
     */
    private function isResultCacheEntry(string $name): bool
    {
        // AnalysisFingerprint supplies exactly 64 lowercase hex digits before the JSON suffix.
        return $name === '.eviction.lock' || $name === ResultCache::IGNORE_FILE || preg_match('/^[a-f0-9]{64}\.json$/D', $name) === 1;
    }

    /**
     * Resolves a requested path against the project root after normalizing separators.
     *
     * @param string $path - Relative or absolute path as typed by the user.
     *
     * @return string - Normalized absolute input, or the root joined to relative input; empty input selects the root.
     */
    private function absolutePath(string $path): string
    {
        // On POSIX a backslash or leading space is a literal filename character; never rewrite it to a slash separator.
        if (DIRECTORY_SEPARATOR === '/' && (str_contains($path, '\\') || trim($path) !== $path)) {
            return str_starts_with($path, '/') ? $path : $this->projectRoot . '/' . $path;
        }

        return PathHelper::resolveAgainst($this->projectRoot, $path);
    }

    /**
     * Uses realpath() when available, otherwise normalizes separators and collapses dot segments textually.
     *
     * @param string $path - Absolute path to canonicalise; need not exist on disk.
     *
     * @return string - Resolved path when realpath() succeeds; normalized, dot-collapsed input otherwise.
     */
    private function canonicalPath(string $path): string
    {
        return PathHelper::canonical($path);
    }

    /**
     * Renders a path for user-facing output relative to the project root; the root itself renders as ".".
     *
     * @param string $path - Absolute path to render for display.
     *
     * @return string - Root-relative path ("." for the root), or the canonical absolute path for an input outside the root.
     */
    private function displayPath(string $path): string
    {
        // A link can lead to a name with a literal backslash. Keep that name, because changing it to a slash would name another file.
        $native = realpath($path) ?: $path;
        if (DIRECTORY_SEPARATOR === '/' && str_contains($native, '\\')) {
            $prefix = rtrim($this->canonicalPath($this->projectRoot), '/') . '/';

            return str_starts_with($native, $prefix) ? substr($native, strlen($prefix)) : $native;
        }

        return PathHelper::relativeToRoot($path, $this->projectRoot) ?? PathHelper::canonical($path);
    }

    /**
     * Reports whether a minified ignore record names a supported source file and belongs in the ignored-path report.
     *
     * @param IgnoreDecision $decision - The ignore verdict for the walked file.
     * @param string         $path - Absolute path of the walked file.
     *
     * @return bool - True when the verdict is the minified class and the file is a type gruff-php scans.
     */
    private function isListedMinifiedFile(IgnoreDecision $decision, string $path): bool
    {
        return $decision->pattern === PathIgnoreResolver::MINIFIED_FILE_PATTERN && self::sourceType($path) !== null;
    }

    /**
     * Classifies a path from its extension and basename so discovery keeps only names mapped to PHP or text scanning.
     *
     * @param string $path - Path whose extension and basename decide the source type.
     *
     * @return string|null - SourceFile::TYPE_PHP or SourceFile::TYPE_TEXT for supported files; null for unsupported files.
     */
    public static function sourceType(string $path): ?string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));


        if ($extension === self::PHP_EXTENSION) {
            return SourceFile::TYPE_PHP;
        }


        if (
            in_array($extension, self::TEXT_EXTENSIONS, true)
            || in_array(basename($path), self::TEXT_FILENAMES, true)
            || self::isEnvLikeFile($path)
        ) {
            return SourceFile::TYPE_TEXT;
        }

        return null;
    }

    /**
     * Reports whether a path uses the .env basename or an .env. prefix.
     *
     * @param string $path - Path whose basename is tested against env-file naming.
     *
     * @return bool - True for the .env basename or an .env. prefix; false otherwise.
     */
    private static function isEnvLikeFile(string $path): bool
    {
        $basename = basename($path);

        return $basename === '.env' || str_starts_with($basename, '.env.');
    }

    /**
     * Combines Git's file list with files the user named directly.
     *
     * @param list<string> $requestedPaths           - Inputs from discover(), with the project root represented by a dot.
     * @param list<string> $configuredIgnorePatterns - Globs checked against both requested paths and the files Git lists.
     *
     * @return SourceDiscoveryResult|null - Git-based discovery result, or null to request a filesystem fallback.
     */
    private function discoverGitVisible(array $requestedPaths, array $configuredIgnorePatterns): ?SourceDiscoveryResult
    {
        // Outside a Git worktree there is no tracked view, so the caller falls back to the filesystem walk.
        if (!$this->isGitWorkTree()) {
            return null;
        }

        $request = $this->buildGitDiscoveryRequest($requestedPaths, $configuredIgnorePatterns);
        if ($request === null) {
            return null;
        }

        // If no operand survives filtering, calling git ls-files without pathspecs would select the whole project.
        if ($request['pathspecs'] === []) {
            return $this->emptyGitDiscoveryResult($request['missingPaths'], $request['ignoredDetails'], $request['skippedLinks']);
        }

        $visiblePaths = $this->gitVisiblePaths($request['pathspecs']);
        if ($visiblePaths === null) {
            return null;
        }

        // A file named directly still belongs in the scan if Git omitted it because of an ignore rule.
        $explicitFilePathspecs = array_values(array_map(
            static fn(array $requestedPath): string => $requestedPath['pathspec'],
            array_filter(
                $request['requestedExistingPaths'],
                static fn(array $requestedPath): bool => $requestedPath['isFile'],
            ),
        ));
        $visiblePaths = array_values(array_unique(array_merge($visiblePaths, $explicitFilePathspecs)));
        sort($visiblePaths, SORT_STRING);

        $ignoredDetails = array_merge(
            $request['ignoredDetails'],
            $this->ignoredRequestedGitPaths($request['requestedExistingPaths'], $visiblePaths),
        );
        $sourceResult   = $this->sourceFilesFromGitVisiblePaths($visiblePaths, $configuredIgnorePatterns, $explicitFilePathspecs);
        $files          = $sourceResult['files'];
        $ignoredDetails = array_merge($ignoredDetails, $sourceResult['ignoredDetails']);
        $skippedLinks   = array_merge($request['skippedLinks'], $sourceResult['skippedLinks']);
        $missingPaths   = $request['missingPaths'];

        ksort($files, SORT_STRING);
        sort($missingPaths, SORT_STRING);
        $ignoredDetails = $this->finalizeIgnored($ignoredDetails);

        return new SourceDiscoveryResult(
            files:              array_values($files),
            missingPaths:       $missingPaths,
            ignoredPaths:       $this->pathsFromDetails($ignoredDetails),
            ignoredPathDetails: $ignoredDetails,
            skippedLinks:       $this->finalizeLinks($skippedLinks),
        );
    }

    /**
     * Resolves existing, allowed requested paths into Git pathspecs and records missing or ignored inputs and skipped links.
     * Returns null if an existing, non-ignored request resolves outside the project root.
     *
     * @param list<string> $requestedPaths           - Files and directories to check, defaulting to the project root in discover().
     * @param list<string> $configuredIgnorePatterns - Project config ignore patterns used to preclassify requested paths.
     *
     * @return array|null - Git query inputs and prior exclusions, or null for an allowed path outside the root.
     * @phpstan-return array{
     *     missingPaths: list<string>,
     *     ignoredDetails: list<IgnoredPath>,
     *     skippedLinks: list<string>,
     *     pathspecs: list<string>,
     *     requestedExistingPaths: list<array{absolutePath: string, pathspec: string, isFile: bool}>
     * }|null
     */
    private function buildGitDiscoveryRequest(array $requestedPaths, array $configuredIgnorePatterns): ?array
    {
        $missingPaths   = [];
        $ignoredDetails = [];
        $skippedLinks   = [];
        $pathspecs      = [];
        /** @var list<array{absolutePath: string, pathspec: string, isFile: bool}> $requestedExistingPaths - Requests checked after Git output. */
        $requestedExistingPaths = [];


        foreach ($requestedPaths as $path) {
            $absolutePath = $this->absolutePath($path);


            if (!file_exists($absolutePath)) {
                $missingPaths[] = $path;
                continue;
            }

            $displayPath    = $this->operandDisplayPath($absolutePath);
            $isExplicitFile = is_file($absolutePath);
            // Naming a link asks about its target, so a changed target is enough.
            if ($isExplicitFile && !$this->isInDiffScope($absolutePath, $displayPath) && !isset($this->changed[$displayPath])) {
                continue;
            }
            $decision       = $this->ignoreResolver->decide(
                $displayPath,
                $absolutePath,
                $configuredIgnorePatterns,
                false,
                $isExplicitFile,
            );

            if ($decision->ignored) {
                // The user asked for this path by name, so refuse a name the ignored list would have to leave out.
                $this->requirePortablePath($displayPath, $displayPath);
                $ignoredDetails[] = IgnoredPath::from($displayPath, $decision);
                continue;
            }

            if ($isExplicitFile && self::sourceType($absolutePath) !== null) {
                // The pathspec below names the link's target, so record the link while its own name is known.
                if ($this->skipsNamedSymlink($absolutePath, $displayPath, $configuredIgnorePatterns, false, $skippedLinks)) {
                    continue;
                }
                // Git pathspecs use forward slashes, so check ambiguous native names before converting the operand.
                $this->requirePortablePath($absolutePath, $displayPath);
            }
            if (DIRECTORY_SEPARATOR === '/' && str_contains($absolutePath . $displayPath, '\\')) {
                // Unsupported files contribute no source or pathspec. Keep Git filtering for the other operands.
                if ($isExplicitFile) {
                    continue;
                }
                $this->requirePortablePath($absolutePath, $displayPath);
            }
            $pathspec = $this->gitPathspec($absolutePath);
            // If one path lies outside the root, use filesystem discovery for the entire request.
            if ($pathspec === null) {
                return null;
            }

            $pathspecs[]              = $pathspec;
            $requestedExistingPaths[] = [
                'absolutePath' => $absolutePath,
                'pathspec'     => $pathspec,
                'isFile'       => is_file($absolutePath),
            ];
        }

        return [
            'missingPaths'           => $missingPaths,
            'ignoredDetails'         => $ignoredDetails,
            'skippedLinks'           => $skippedLinks,
            'pathspecs'              => $pathspecs,
            'requestedExistingPaths' => $requestedExistingPaths,
        ];
    }

    /**
     * Preserves the reasons for skipping every input when there is nothing left to ask Git to list.
     *
     * @param list<string>      $missingPaths - Requested paths that were already known to be absent.
     * @param list<IgnoredPath> $ignoredDetails - Ignored requested paths collected before Git listing.
     * @param list<string>      $skippedLinks - Symbolic links requested by name and left out.
     *
     * @return SourceDiscoveryResult - No source files, with sorted missing paths, deduplicated ignore records and skipped links.
     */
    private function emptyGitDiscoveryResult(array $missingPaths, array $ignoredDetails, array $skippedLinks): SourceDiscoveryResult
    {
        sort($missingPaths, SORT_STRING);
        $ignoredDetails = $this->finalizeIgnored($ignoredDetails);

        return new SourceDiscoveryResult(
            files:              [],
            missingPaths:       $missingPaths,
            ignoredPaths:       $this->pathsFromDetails($ignoredDetails),
            ignoredPathDetails: $ignoredDetails,
            skippedLinks:       $this->finalizeLinks($skippedLinks),
        );
    }

    /**
     * Records Git ignore rules for requested paths that have no matching visible file.
     *
     * @param list<array{absolutePath: string, pathspec: string, isFile: bool}> $requestedExistingPaths - Existing operands for visibility checks.
     *
     * @param list<string> $visiblePaths - Git-listed paths plus explicitly requested files.
     *
     * @return list<IgnoredPath> - One record per unmatched request with a Git ignore rule; empty when none qualify.
     */
    private function ignoredRequestedGitPaths(array $requestedExistingPaths, array $visiblePaths): array
    {
        $ignoredDetails = [];


        foreach ($requestedExistingPaths as $requestedPath) {

            if ($this->hasVisibleFileForPathspec($requestedPath['pathspec'], $visiblePaths, $requestedPath['isFile'])) {
                continue;
            }

            $displayPath = $this->displayPath($requestedPath['absolutePath']);
            $gitRule     = $this->ignoreResolver->gitIgnoreRule($requestedPath['pathspec']);

            if ($gitRule !== null) {
                $this->requirePortablePath($displayPath, $displayPath);
                $ignoredDetails[] = new IgnoredPath($displayPath, PathIgnoreResolver::SOURCE_GITIGNORE, $gitRule);
            }
        }

        return $ignoredDetails;
    }

    /**
     * Turns Git-listed paths and explicit file operands into source files, ignore records and skipped links.
     *
     * @param list<string> $visiblePaths - Git-listed paths plus explicit file operands.
     * @param list<string> $configuredIgnorePatterns - Project config ignore patterns applied before creating SourceFile objects.
     * @param list<string> $explicitFilePathspecs    - Files requested directly, including any omitted from Git's listing.
     *
     * @return array{files: array<string, SourceFile>, ignoredDetails: list<IgnoredPath>, skippedLinks: list<string>} - Accepted files by
     *     canonical path, recorded exclusions and links left out of the scan.
     */
    private function sourceFilesFromGitVisiblePaths(
        array $visiblePaths,
        array $configuredIgnorePatterns,
        array $explicitFilePathspecs,
    ): array
    {
        $files          = [];
        $ignoredDetails = [];
        $skippedLinks   = [];


        foreach ($visiblePaths as $displayPath) {
            $this->appendGitVisibleSourceFile(
                $displayPath,
                $configuredIgnorePatterns,
                in_array($displayPath, $explicitFilePathspecs, true),
                $files,
                $ignoredDetails,
                $skippedLinks,
            );
        }

        return [
            'files'          => $files,
            'ignoredDetails' => $ignoredDetails,
            'skippedLinks'   => $skippedLinks,
        ];
    }

    /**
     * Adds a source file or an ignore record after applying config and built-in exclusions.
     * Explicit file operands bypass built-in exclusions except VCS internals.
     *
     * @param string $displayPath - Root-relative Git-listed path or explicit file operand to classify.
     * @param list<string>              $configuredIgnorePatterns - Additional ignore patterns from config.
     * @param bool                      $isExplicitFile - Whether this path was supplied as an existing file operand.
     * @param array<string, SourceFile> $files - Accepted files keyed by canonical path; updated in place.
     * @param list<IgnoredPath>         $ignoredDetails - Ignore records for paths held back; appended in place.
     * @param list<string>              $skippedLinks - Symbolic links left out of the scan; appended in place.
     *
     * @return void - Updates the file map, ignore records or skipped links in place when the path qualifies.
     */
    private function appendGitVisibleSourceFile(
        string $displayPath,
        array  $configuredIgnorePatterns,
        bool   $isExplicitFile,
        array  &$files,
        array  &$ignoredDetails,
        array  &$skippedLinks,
    ): void {
        $absolutePath = $this->projectRoot . '/' . $displayPath;

        // Git can list a path that is no longer a regular file (deleted or a directory); skip it.
        if (!is_file($absolutePath)) {
            return;
        }

        if (!$this->isInDiffScope($absolutePath, $displayPath)) {
            return;
        }
        $relativeDisplayPath = $this->displayPath($absolutePath);
        // Git still lists the files of a tracked folder that a link to an outside folder has replaced.
        if (PathHelper::isAbsolute($relativeDisplayPath) && PathHelper::leadsToExternalFolder($absolutePath, $this->projectRoot)) {
            return;
        }
        $ignorePath = is_link($absolutePath) ? $displayPath : $relativeDisplayPath;

        $decision = $this->ignoreResolver->decide(
            $ignorePath,
            $absolutePath,
            $configuredIgnorePatterns,
            false,
            $isExplicitFile,
            false,
        );
        // Patterns apply to paths in the project, so an outside target's absolute path must not match one.
        if (!$decision->ignored && $ignorePath !== $relativeDisplayPath && !$this->isExternalLink($absolutePath)) {
            $decision = $this->ignoreResolver->decide(
                $relativeDisplayPath,
                $absolutePath,
                $configuredIgnorePatterns,
                false,
                $isExplicitFile,
                false,
            );
        }
        // Omit unsupported files such as jquery.min.js from the list of minified files skipped by the scan.
        if ($decision->ignored && $decision->pattern === PathIgnoreResolver::MINIFIED_FILE_PATTERN && self::sourceType($absolutePath) === null) {
            return;
        }

        if ($decision->ignored) {
            // Git lists individual files. Keep configured exclusions, nested caches and unrelated files visible in the skip report.
            if ($decision->source === PathIgnoreResolver::SOURCE_DEFAULT
                && !is_link($absolutePath)
                && dirname($relativeDisplayPath) === ResultCache::DIRECTORY
                && $this->isResultCacheEntry(basename($relativeDisplayPath))) {
                return;
            }

            $ignoredDisplayPath = $decision->source === PathIgnoreResolver::SOURCE_CONFIG
                ? $this->configuredIgnoredDisplayPath($absolutePath, $configuredIgnorePatterns)
                : $relativeDisplayPath;
            $ignoredDetails[] = new IgnoredPath(
                $ignoredDisplayPath,
                (string) $decision->source,
                (string) $decision->pattern,
            );

            return;
        }

        $type = self::sourceType($absolutePath);

        if ($type === null) {

            return;
        }

        if ($this->skipsSymlink($absolutePath, $skippedLinks)) {
            return;
        }
        $this->requirePortablePath($displayPath, $relativeDisplayPath);
        $canonicalPath         = $this->canonicalPath($absolutePath);
        $files[$canonicalPath] = new SourceFile($canonicalPath, $relativeDisplayPath, $type);
    }

    /**
     * Names an operand for scope and exclusion checks. A link stands for its target, unless the target has no name in the project.
     *
     * @param string $path - Native path of an existing operand.
     *
     * @return string - Project-relative target name, the link's own name when it leads outside, or an absolute path for other outside operands.
     */
    private function operandDisplayPath(string $path): string
    {
        return $this->isExternalLink($path) ? $this->linkAwareDisplayPath($path) : $this->displayPath($path);
    }

    /**
     * Reports whether a link leads to a file outside the project, which a report has no project-relative name for.
     * It can arrive by name too, because a changed-only branch comparison passes each changed file as an operand.
     *
     * @param string $path - Native file path selected for analysis.
     *
     * @return bool - True only for a symbolic link whose final target is outside the project root.
     */
    private function isExternalLink(string $path): bool
    {
        return is_link($path) && PathHelper::relativeToRoot($path, $this->projectRoot) === null;
    }

    /**
     * Leaves out a symbolic link that leads outside the project, or any link in a diff scan, and records its name.
     * Callers check ignore rules and the source type first, so the record holds only links the scan would otherwise read.
     *
     * @param string       $path - Native file path selected for analysis.
     * @param list<string> $skippedLinks - Project-relative names of links left out so far; appended in place.
     *
     * @return bool - True when the caller must skip this path. A full scan reads a link whose target is inside the project.
     * @throws DomainException - When the link's own name cannot appear in a report.
     */
    private function skipsSymlink(string $path, array &$skippedLinks): bool
    {
        if (!is_link($path) || ($this->changed === null && !$this->isExternalLink($path))) {
            return false;
        }

        $link = $this->linkAwareDisplayPath($path);
        $this->requirePortablePath($link, $link);
        $skippedLinks[] = $link;

        return true;
    }

    /**
     * Decides whether the scan leaves out a link it received by name. In a diff scan, a target that changed is checked even through a link.
     *
     * @param string       $path - Native path of the requested file.
     * @param string       $target - Project-relative name of the file the path resolves to.
     * @param list<string> $configuredIgnorePatterns - Globs from paths.ignore.
     * @param bool         $shouldIncludeIgnored - Whether the scan bypasses built-in exclusions.
     * @param list<string> $skippedLinks - Project-relative names of links left out so far; appended in place.
     *
     * @return bool - True when the caller must skip this path. A link excluded by its own name is skipped without a record.
     * @throws DomainException - When the link's own name cannot appear in a report.
     */
    private function skipsNamedSymlink(string $path, string $target, array $configuredIgnorePatterns, bool $shouldIncludeIgnored, array &$skippedLinks): bool
    {
        if (!is_link($path) || (!$this->isExternalLink($path) && ($this->changed === null || isset($this->changed[$target])))) {
            return false;
        }

        return $this->ignoreResolver->decide($this->linkAwareDisplayPath($path), $path, $configuredIgnorePatterns, $shouldIncludeIgnored, true)->ignored
            || $this->skipsSymlink($path, $skippedLinks);
    }

    /**
     * Limit path checks to the diff. Changed symbolic links remain eligible until ignore and source-type checks decide whether they are analysable.
     *
     * @param string $path - Native file being considered.
     * @param string $display - Git name or resolved project-relative path.
     *
     * @return bool - True when the diff allows the file or no diff filter applies. Ignore rules still apply.
     */
    private function isInDiffScope(string $path, string $display): bool
    {
        if ($this->changed === null) {
            return true;
        }
        if (is_link($path)) {
            return isset($this->changed[$this->linkAwareDisplayPath($path)]);
        }

        return isset($this->changed[$display]);
    }

    /**
     * Computes the root-relative path of a symbolic link itself rather than its resolved target.
     *
     * @param string $path - Native filesystem path to a symbolic link.
     *
     * @return string - Project-relative link path preserving the link's own basename.
     */
    private function linkAwareDisplayPath(string $path): string
    {
        $parent = $this->displayPath(dirname($path));

        return ($parent === '.' ? '' : $parent . '/') . basename($path);
    }

    /**
     * Check that the report can identify this file by its project-relative path on every platform.
     *
     * @param string $native - Native filename from the directory entry or Git.
     * @param string $display - Project-relative path used by the report.
     *
     * @return void - Accepts paths the report can represent without changing their meaning.
     * @throws DomainException - When the path resolves outside the project or has an ambiguous spelling.
     */
    private function requirePortablePath(string $native, string $display): void
    {
        $error = $this->portablePathError($native, $display);
        if ($error !== null) {
            throw new DomainException($error);
        }
    }

    /**
     * Explains why a report could not identify a file by this path.
     *
     * @param string $native - Native filename from the directory entry or Git.
     * @param string $display - Project-relative path used by the report.
     *
     * @return string|null - Message for the user, or null when the report can show the path.
     */
    private function portablePathError(string $native, string $display): ?string
    {
        if (str_starts_with($display, '/')) {
            return 'A source path resolves outside the project root.';
        }
        // A leading letter and colon is a drive prefix in machine reports, even on POSIX.
        if ((DIRECTORY_SEPARATOR === '/' && str_contains($native . $display, '\\')) || preg_match('/^[A-Za-z]:/', $display) === 1) {
            return 'A source path has a drive prefix or literal backslash. Rename it or exclude it from the scan.';
        }

        return null;
    }

    /**
     * Reports whether the project root sits inside a Git worktree, which gates all Git-based discovery.
     *
     * @return bool - True when git rev-parse succeeds and reports that the project root is inside a worktree.
     */
    private function isGitWorkTree(): bool
    {
        $output = GitFileQuery::run($this->projectRoot, ['rev-parse', '--is-inside-work-tree']);

        return $output !== null && trim($output) === 'true';
    }

    /**
     * Lists tracked files and untracked files that Git does not ignore.
     *
     * @param list<string> $pathspecs - Requested paths passed after --. The caller handles an empty request.
     *
     * @return list<string>|null - Sorted, unique paths. An empty list means no matches. Null requests a filesystem walk after a nonzero exit.
     */
    private function gitVisiblePaths(array $pathspecs): ?array
    {
        $output = GitFileQuery::run($this->projectRoot, [
            'ls-files', '--cached', '--others', '--exclude-standard', '-z', '--',
            ...array_unique($pathspecs),
        ]);

        if ($output === null) {
            return null;
        }

        // Git's -z option separates paths with NUL bytes so a newline in a filename stays intact.
        $paths = array_filter(explode("\0", $output), static fn(string $path): bool => $path !== '');
        $paths = array_values(array_unique($paths));
        sort($paths, SORT_STRING);

        return $paths;
    }

    /**
     * Converts an existing path to a project-relative argument for Git.
     *
     * @param string $absolutePath - Existing absolute path to express relative to the project root.
     *
     * @return string|null - Root-relative path, '.' for the root, or null when the canonical path lies outside it.
     */
    private function gitPathspec(string $absolutePath): ?string
    {
        $root          = rtrim($this->canonicalPath($this->projectRoot), '/');
        $canonicalPath = $this->canonicalPath($absolutePath);


        if ($canonicalPath === $root) {
            return '.';
        }


        if (str_starts_with($canonicalPath, $root . '/')) {
            return substr($canonicalPath, strlen($root) + 1);
        }

        return null;
    }

    /**
     * Reports whether a requested pathspec matches an entry in the supplied visible-path set.
     *
     * @param string       $pathspec - Requested pathspec to look for among the visible paths.
     * @param list<string> $visiblePaths - Git-listed paths plus explicitly requested files.
     * @param bool         $isFile - True when the request was a file, so only an exact match counts; directories also match by prefix.
     *
     * @return bool - Whether any visible path matches; root requests match any entry, and file requests require equality.
     */
    private function hasVisibleFileForPathspec(string $pathspec, array $visiblePaths, bool $isFile): bool
    {
        $normalizedPathspec = trim($pathspec, '/');

        // A root-level request matches as long as the supplied visible-path set is nonempty.
        if ($normalizedPathspec === '' || $normalizedPathspec === '.') {
            return $visiblePaths !== [];
        }


        foreach ($visiblePaths as $visiblePath) {

            if ($isFile && $visiblePath === $normalizedPathspec) {
                return true;
            }


            if (!$isFile && ($visiblePath === $normalizedPathspec || str_starts_with($visiblePath, $normalizedPathspec . '/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Uses a matching literal dir/** prefix to report an ignored directory instead of every file beneath it.
     *
     * @param string       $path - Absolute path of the ignored file to present compactly.
     * @param list<string> $patterns - Configured patterns checked for a literal directory prefix ending in /**.
     *
     * @return string - First matching dir/** base, or the ignored file's display path when no literal base matches.
     */
    private function configuredIgnoredDisplayPath(string $path, array $patterns): string
    {
        $displayPath = $this->displayPath($path);


        foreach ($patterns as $pattern) {
            $normalizedPattern = trim(str_replace('\\', '/', $pattern), '/');

            if (!str_ends_with($normalizedPattern, '/**')) {
                continue;
            }

            $base = substr($normalizedPattern, 0, -3);

            if ($displayPath === $base || str_starts_with($displayPath, $base . '/')) {
                // A shared directory display path lets later deduplication collapse files covered by the same recursive directory pattern.
                return $base;
            }
        }

        return $displayPath;
    }

    /**
     * Keeps the first reason recorded for each path when several discovery steps exclude it.
     * Leaves out a path the report cannot show. The scan never reads an excluded file, so its name must not stop the run.
     *
     * @param list<IgnoredPath> $ignoredDetails - Ignored-path records that may contain duplicate paths from different discovery stages.
     *
     * @return list<IgnoredPath> - One record per path, sorted by path for stable reports.
     */
    private function finalizeIgnored(array $ignoredDetails): array
    {
        $byPath = [];
        foreach ($ignoredDetails as $ignoredPath) {
            if ($this->portablePathError($ignoredPath->path, $ignoredPath->path) !== null) {
                continue;
            }
            $byPath[$ignoredPath->path] ??= $ignoredPath;
        }

        $uniqueRecords = array_values($byPath);
        usort($uniqueRecords, static fn(IgnoredPath $left, IgnoredPath $right): int => strcmp($left->path, $right->path));

        return $uniqueRecords;
    }

    /**
     * Names each skipped link once when a link matches more than one requested path.
     *
     * @param list<string> $skippedLinks - Project-relative link names in discovery order, possibly repeated.
     *
     * @return list<string> - Unique names, sorted for stable reports.
     */
    private function finalizeLinks(array $skippedLinks): array
    {
        $uniqueLinks = array_values(array_unique($skippedLinks));
        sort($uniqueLinks, SORT_STRING);

        return $uniqueLinks;
    }

    /**
     * Keeps the plain ignoredPaths list in the same order as the detailed ignore records.
     *
     * @param list<IgnoredPath> $ignoredDetails - Final ignore records in report order.
     *
     * @return list<string> - Display paths for callers that read only ignoredPaths.
     */
    private function pathsFromDetails(array $ignoredDetails): array
    {
        return array_map(static fn(IgnoredPath $ignoredPath): string => $ignoredPath->path, $ignoredDetails);
    }
}

<?php

declare(strict_types=1);

namespace GruffPhp\Engine\Source;

/**
 * Gives source discovery and check-ignore the same reason for excluding a path.
 * Callers can check Gruff's rules without running Git and ask Git separately for the matching ignore pattern.
 */
final readonly class PathIgnoreResolver
{
    /**
     * A path matched a configured paths.ignore glob.
     */
    public const SOURCE_CONFIG = 'config';

    /**
     * A path matched a built-in ignored directory such as vendor or node_modules.
     */
    public const SOURCE_DEFAULT = 'default';

    /**
     * A path matched generated-file handling outside the default directory policy.
     */
    public const SOURCE_GENERATED = 'generated';

    /**
     * A path is excluded by Git ignore rules.
     */
    public const SOURCE_GITIGNORE = 'gitignore';

    /** @var list<string> */
    private const VCS_DIRECTORIES = [
        '.git',
        '.hg',
        '.svn',
    ];

    /**
     * Directory scans skip Gruff's own results even when .gitignore omits the cache.
     * Users can still request a cached file explicitly or pass --include-ignored.
     *
     * @var list<string>
     */
    private const TOOL_CACHE_DIRECTORIES = [
        '.gruff-cache',
    ];

    /** @var list<string> */
    private const FALLBACK_DIRECTORIES = [
        '.fleet',
        '.idea',
        '.phpunit.cache',
        '.vscode',
        'build',
        'coverage',
        'node_modules',
        'var/cache',
    ];

    /**
     * Directories treated as dependency copies or build output under FAMILY-CONTRACT.md section 7.
     * They match at any depth and ignore ASCII case, even when a governing `.gitignore` exists.
     * `build` and `coverage` remain fallback-only directories.
     *
     * @var list<string>
     */
    private const THIRD_PARTY_DIRECTORIES = ['bower_components', 'dist', 'third-party', 'third_party', 'vendor', 'vendors'];

    /**
     * Pattern recorded for a minified file such as `jquery.min.js`, which section 7 skips as generated.
     */
    public const MINIFIED_FILE_PATTERN = '*.min.*';

    /**
     * Sets the root for Git queries and the upward search for .gitignore files.
     *
     * @param string $projectRoot - Project root used to evaluate Git ignore rules.
     */
    public function __construct(private string $projectRoot)
    {
    }

    /**
     * An explicit file or --include-ignored bypasses Gruff's defaults except for VCS internals.
     * Use gitIgnoreRule() separately to find the Git pattern behind an exclusion.
     *
     * @param string       $displayPath - Project-relative display path used for glob and directory matching.
     * @param string       $absolutePath - Absolute path used for directory detection and ancestor `.gitignore` checks.
     * @param list<string> $configuredPatterns - Configured paths.ignore glob patterns.
     * @param bool         $shouldIncludeIgnored - When true, bypass non-config, non-VCS exclusions.
     * @param bool         $isExplicitFile - When true, the caller requested this existing file directly.
     * @param bool|null    $isDirectory          - Null checks the filesystem. Pass true to test a directory that does not exist yet.
     *
     * @return IgnoreDecision - Whether the path is ignored and, if so, the source and pattern behind it.
     */
    public function decide(
        string $displayPath,
        string $absolutePath,
        array $configuredPatterns,
        bool $shouldIncludeIgnored,
        bool $isExplicitFile = false,
        ?bool $isDirectory = null,
    ): IgnoreDecision {
        $configuredPattern = $this->matchedConfiguredPattern($displayPath, $configuredPatterns);
        if ($configuredPattern !== null) {
            // Configured paths.ignore wins first and unconditionally, even when ignored files are requested.
            return IgnoreDecision::ignored(self::SOURCE_CONFIG, $configuredPattern);
        }

        $vcsDirectory = $this->matchedVcsDirectory($displayPath);
        if ($vcsDirectory !== null) {
            return IgnoreDecision::ignored(self::SOURCE_DEFAULT, $vcsDirectory);
        }

        if ($shouldIncludeIgnored || $isExplicitFile) {
            return IgnoreDecision::notIgnored();
        }

        $isDirectory ??= is_dir($absolutePath);
        $toolCacheDirectory = self::matchedDirectorySegment($displayPath, self::TOOL_CACHE_DIRECTORIES, $isDirectory);
        if ($toolCacheDirectory !== null) {
            return IgnoreDecision::ignored(self::SOURCE_DEFAULT, $toolCacheDirectory);
        }

        $thirdPartyDirectory = self::matchedThirdPartyDirectory($displayPath, $isDirectory);
        // Directory scans skip dependency copies and build output such as dist even when Git tracks them.
        if ($thirdPartyDirectory !== null) {
            return IgnoreDecision::ignored(self::SOURCE_DEFAULT, $thirdPartyDirectory);
        }

        if (!$isDirectory && self::isMinifiedName(basename(str_replace('\\', '/', $displayPath)))) {
            return IgnoreDecision::ignored(self::SOURCE_DEFAULT, self::MINIFIED_FILE_PATTERN);
        }

        $defaultDirectory = $this->matchedDefaultDirectory($displayPath);
        if ($defaultDirectory !== null && $this->shouldApplyFallbackAt($absolutePath)) {
            return IgnoreDecision::ignored(self::SOURCE_DEFAULT, $defaultDirectory);
        }

        return IgnoreDecision::notIgnored();
    }

    /**
     * Finds an always-blocked VCS directory component in a path.
     *
     * @param string $displayPath - Project-relative display path being tested.
     *
     * @return string|null - The matching VCS token, or null when the path is outside VCS internals.
     */
    public function matchedVcsDirectory(string $displayPath): ?string
    {
        return self::matchedDirectorySegment($displayPath, self::VCS_DIRECTORIES);
    }

    /**
     * Reports the first matching directory along the path, even when several exclusions apply.
     *
     * @param string       $displayPath - Project-relative display path being tested.
     * @param list<string> $directories - Exact directory segment names to look for.
     * @param bool         $isDirectory - False skips the filename. VCS checks include the last segment even when the path type is unknown.
     *
     * @return string|null - The matched directory name, or null when absent from the path.
     */
    private static function matchedDirectorySegment(string $displayPath, array $directories, bool $isDirectory = true): ?string
    {
        $segments = explode('/', trim(str_replace('\\', '/', $displayPath), '/'));

        if (!$isDirectory) {
            array_pop($segments);
        }

        foreach ($segments as $segment) {
            if (in_array($segment, $directories, true)) {
                return $segment;
            }
        }

        return null;
    }

    /**
     * When several globs match, check-ignore reports the first one in paths.ignore order.
     *
     * @param string       $displayPath - Project-relative display path being tested.
     * @param list<string> $patterns - Configured paths.ignore glob patterns.
     *
     * @return string|null - The matching pattern, or null if no configured glob matches.
     */
    public function matchedConfiguredPattern(string $displayPath, array $patterns): ?string
    {
        $normalizedDisplayPath = str_replace('\\', '/', $displayPath);


        foreach ($patterns as $pattern) {

            if ($this->matchesPathPattern($normalizedDisplayPath, $pattern)) {

                return $pattern;
            }
        }

        return null;
    }

    /**
     * Finds the first match in fallback list order. The caller decides whether fallback exclusions apply.
     *
     * @param string $displayPath - Project-relative display path being tested.
     *
     * @return string|null - Matching fallback token, or null when none is present in the path.
     */
    public function matchedDefaultDirectory(string $displayPath): ?string
    {
        $normalizedDisplayPath = str_replace('\\', '/', $displayPath);
        $segments              = explode('/', trim($normalizedDisplayPath, '/'));


        foreach (self::FALLBACK_DIRECTORIES as $ignoredDirectory) {
            $ignoredSegments = explode('/', $ignoredDirectory);
            $ignoredCount    = count($ignoredSegments);

            // A pattern such as var/cache must match consecutive path segments at any depth.
            for ($start = 0, $lastStart = count($segments) - $ignoredCount; $start <= $lastStart; $start++) {

                if (array_slice($segments, $start, $ignoredCount) === $ignoredSegments) {

                    return $ignoredDirectory;
                }
            }
        }

        return null;
    }

    /**
     * Matches the outermost dependency or build directory using ASCII case folding.
     * For example, a/Vendor/X.php matches vendor, while a file named dist has no matching directory.
     *
     * @param string $displayPath - Project-relative display path being tested.
     * @param bool   $isDirectory - Whether the path itself is a directory, which makes its own name eligible.
     *
     * @return string|null - The lowercase directory name, or null if no directory matches.
     */
    private static function matchedThirdPartyDirectory(string $displayPath, bool $isDirectory): ?string
    {
        $segments = explode('/', trim(str_replace('\\', '/', $displayPath), '/'));
        if (!$isDirectory) {
            array_pop($segments);
        }


        foreach ($segments as $segment) {
            $lowered = strtr($segment, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
            if (in_array($lowered, self::THIRD_PARTY_DIRECTORIES, true)) {
                return $lowered;
            }
        }

        return null;
    }

    /**
     * Recognises minified filenames such as JQUERY.MIN.JS regardless of ASCII case.
     *
     * @param string $fileName - Base name of the candidate file.
     *
     * @return bool - True when the name marks a minified file.
     */
    public static function isMinifiedName(string $fileName): bool
    {
        // Require one dot-free extension after .min. so the source map app.min.js.map stays outside this rule.
        return preg_match('/\\.min\\.[^.]+$/D', strtr($fileName, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')) === 1;
    }

    /**
     * A .gitignore between the parent directory and the project root disables fallback exclusions even if no pattern matches.
     *
     * @param string $absolutePath - Candidate path, resolved when possible before its parent chain is inspected.
     *
     * @return bool - True for paths outside the root, or when no governing ancestor .gitignore is found.
     */
    private function shouldApplyFallbackAt(string $absolutePath): bool
    {
        $root      = rtrim(str_replace('\\', '/', realpath($this->projectRoot) ?: $this->projectRoot), '/');
        $candidate = str_replace('\\', '/', realpath($absolutePath) ?: $absolutePath);
        $parent    = rtrim(str_replace('\\', '/', dirname($candidate)), '/');

        if ($parent !== $root && !str_starts_with($parent, $root . '/')) {
            return true;
        }

        while (true) {
            if (is_file($parent . '/.gitignore')) {
                return false;
            }
            if ($parent === $root) {
                return true;
            }

            $next = rtrim(str_replace('\\', '/', dirname($parent)), '/');
            if ($next === $parent) {
                return true;
            }
            $parent = $next;
        }
    }

    /**
     * Supplies the Git pattern that check-ignore shows as the reason for an exclusion.
     *
     * @param string $pathspec - Project-relative pathspec to test against Git ignore rules.
     *
     * @return string|null - The pattern, the pathspec if Git omits the pattern, or null if Git exits unsuccessfully.
     */
    public function gitIgnoreRule(string $pathspec): ?string
    {
        $output = GitFileQuery::run($this->projectRoot, ['check-ignore', '--verbose', '--', $pathspec]);

        // Both an unmatched path and a failed Git query leave the caller without a rule to report.
        if ($output === null) {
            return null;
        }

        $output = trim($output);
        if ($output === '') {
            return $pathspec;
        }

        // Git puts the source, line number and pattern before the tab that separates them from the path.
        $columns     = explode("\t", $output, 2);
        $ruleFields  = explode(':', $columns[0]);
        $patternText = trim((string) end($ruleFields));

        return $patternText === '' ? $pathspec : $patternText;
    }

    /**
     * Matches a normalized path against configured globs supporting *, **, and ?.
     * Literal paths match descendants; appending /** to a literal directory path also matches the directory itself.
     *
     * @param string $displayPath - Path with separators already normalized to /; edge slashes are trimmed here.
     * @param string $pattern - Glob with * within a segment, ** across segments, and ? placeholders.
     *
     * @return bool - True when the normalized path matches the pattern.
     */
    private function matchesPathPattern(string $displayPath, string $pattern): bool
    {
        $normalizedPattern = trim(str_replace('\\', '/', $pattern), '/');
        $normalizedPath    = trim($displayPath, '/');

        // A trailing /** matches a directory and everything nested under it.
        if (str_ends_with($normalizedPattern, '/**')) {
            $directoryPrefix = substr($normalizedPattern, 0, -3);

            if ($directoryPrefix !== '' && ($normalizedPath === $directoryPrefix || str_starts_with($normalizedPath, $directoryPrefix . '/'))) {
                return true;
            }
        }


        if ($normalizedPattern === $normalizedPath || str_starts_with($normalizedPath, $normalizedPattern . '/')) {

            return true;
        }

        // Anchors require a whole-path match; single-star and question-mark globs stay within a segment, while double-star may cross segments.
        $regex = '#^' . strtr(preg_quote($normalizedPattern, '#'), [
            '\\*\\*' => '.*',
            '\\*' => '[^/]*',
            '\\?' => '[^/]',
        ]) . '$#';

        return preg_match($regex, $normalizedPath) === 1;
    }
}

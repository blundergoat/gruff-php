<?php

declare(strict_types=1);

namespace GruffPhp\Results\Diff;

use GruffPhp\Support\Subprocess;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

/**
 * Obtains changed paths and line ranges from Git for diff-scoped analysis and hook runs.
 * Local modes select staged, unstaged, or working-tree changes; other values name a base ref.
 * Working-tree mode also includes untracked files that Git does not ignore.
 *
 * The returned ranges support scope filtering; they do not prove that retained findings are newly introduced.
 */
final readonly class GitDiffProvider
{
    /**
     * The parser needs plain hunk headers and predictable a/ and b/ prefixes even when Git uses colours or mnemonic prefixes.
     */
    public const PATCH_OPTIONS = ['--no-color', '--src-prefix=a/', '--dst-prefix=b/', '--relative', '--unified=0', '--no-ext-diff', '--find-renames'];

    /**
     * Read a piped patch and select only the paths that belong to this scan.
     *
     * A Git diff names its files from the repository root, or from the directory Git ran in when made with `git diff --relative` or with
     * Git's `diff.relative` setting. The patch text does not say which, so the files on disk decide.
     *
     * @param string $projectRoot - Package selected for analysis, which may sit below the Git repository root.
     * @param string $patch - A Git diff, or a plain unified patch with package-relative paths. Empty selects no files.
     *
     * @return array{files: list<string>, lines: array<string, list<ChangedLineRange>>} Changed paths and ranges relative to the selected package.
     * @throws DiffException When the patch is malformed or PHP cannot run Git to resolve repository-relative paths.
     */
    public function parseStdinPatch(string $projectRoot, string $patch): array
    {
        $parser = new UnifiedDiffParser();
        $parser->assertStdinPatch($patch);
        // Keep only surviving destination files so a saved `+++ /dev/null` deletion patch never selects an existing file on disk.
        $parsed = $parser->parse($patch, destinationsOnly: true);
        // Plain unified patches use package-relative paths. An empty patch needs no Git lookup.
        if ($parsed['files'] === [] || preg_match('/^diff --git /m', $patch) !== 1) {
            return $parsed;
        }

        $gitPrefix = $this->runGit(['git', 'rev-parse', '--show-prefix'], $projectRoot);
        // Outside a checkout, the paths already describe the scan directory.
        if (!$gitPrefix->isSuccessful()) {
            return $parsed;
        }

        $prefix = rtrim($gitPrefix->getOutput(), "\r\n");
        $files = [];
        $lines = [];
        $launchPrefix = $this->launchDirectoryPrefix($projectRoot);
        $allPatchFiles = $parser->parse($patch)['files'];
        // Read as repository-relative, a `git diff --relative` patch names no file in the project, and the scan would pass with nothing checked.
        if ($launchPrefix !== null && $prefix . $launchPrefix !== '' && $this->patchNamesFilesBelow(
            $projectRoot . str_repeat('/..', substr_count($prefix, '/')),
            $prefix . $launchPrefix,
            $patch,
            $allPatchFiles,
        )) {
            // Git ran in the launch directory, so adding that directory's project-relative name gives the file to scan.
            foreach ($parsed['files'] as $path) {
                $files[] = $launchPrefix . $path;
                $lines[$launchPrefix . $path] = $parsed['lines'][$path];
            }

            return ['files' => $files, 'lines' => $lines];
        }

        // At the repository root, the paths already describe the scan directory.
        if ($prefix === '') {
            return $parsed;
        }

        // Git can include changes from elsewhere in the repository when the user runs git diff inside a nested package.
        foreach ($parsed['files'] as $path) {
            // A similarly named file at the repository root or in a sibling package cannot select a local finding.
            if (str_starts_with($path, $prefix)) {
                $relative = substr($path, strlen($prefix));
                $files[] = $relative;
                $lines[$relative] = $parsed['lines'][$path];
            }
        }

        return ['files' => $files, 'lines' => $lines];
    }

    /**
     * Name the directory the command was launched in, relative to the selected project.
     *
     * @param string $projectRoot - Package selected for analysis.
     *
     * @return string|null - Slash-terminated prefix, empty string at the project root, or null when outside or unreadable.
     */
    private function launchDirectoryPrefix(string $projectRoot): ?string
    {
        $launchDirectory = getcwd();
        $root = realpath($projectRoot);
        // Resolve both through the filesystem, so a symlinked project path still compares equal to the launch directory.
        $launchDirectory = $launchDirectory === false ? false : realpath($launchDirectory);
        // A deleted or unreadable directory cannot be placed inside the project.
        if ($launchDirectory === false || $root === false) {
            return null;
        }
        // At the project root, relative paths need no directory name added.
        if ($launchDirectory === $root) {
            return '';
        }

        $root = rtrim($root, '/\\') . DIRECTORY_SEPARATOR;

        // Git's relative paths from a directory outside the project do not describe the files being scanned.
        return str_starts_with($launchDirectory, $root)
            ? str_replace(DIRECTORY_SEPARATOR, '/', substr($launchDirectory, strlen($root))) . '/'
            : null;
    }

    /**
     * Decide whether a Git diff names its files from the launch directory instead of the repository root.
     *
     * For each file it edits or adds, the patch records the ID of that file's new content. The patch describes the directory in which
     * more of those files hold their recorded content, on disk or staged. When none does in either directory, the directory that holds
     * more of the destinations decides. A tie keeps Git's default, the repository root.
     *
     * @param string $repositoryRoot - Root of the Git repository holding the project.
     * @param string $launchPath - Launch directory relative to the repository root, ending in a slash.
     * @param string $patch - Git diff text read from stdin.
     * @param list<string> $paths - Paths the patch names.
     *
     * @return bool - True when the paths are relative to the launch directory.
     */
    private function patchNamesFilesBelow(string $repositoryRoot, string $launchPath, string $patch, array $paths): bool
    {
        $isBelowLaunchDirectory = static fn(string $path): bool => is_file($repositoryRoot . '/' . $launchPath . $path);
        // A repository-relative path rarely exists below the launch directory, so the usual default diff stops here without asking Git.
        $presentBelow = count(array_filter($paths, $isBelowLaunchDirectory));
        if ($presentBelow === 0) {
            return false;
        }

        $contentIds = $this->newContentIds($patch);
        $below = $this->matchingPatchFilesIn($repositoryRoot, $launchPath, $contentIds);
        $atRoot = $this->matchingPatchFilesIn($repositoryRoot, '', $contentIds);
        // Content is the stronger evidence. The same count above zero in both directories is a real tie.
        if ($below > 0 || $atRoot > 0) {
            return $below > $atRoot;
        }

        // A rename's old name or a deletion may coincidentally exist in the other directory.
        $destinations = (new UnifiedDiffParser())->parse($patch, destinationsOnly: true)['files'];
        return count(array_filter($destinations, $isBelowLaunchDirectory))
            > count(array_filter($destinations, static fn(string $path): bool => is_file($repositoryRoot . '/' . $path)));
    }

    /**
     * Pair each file the patch edits or adds with the ID of its new content.
     *
     * @param string $patch - Git diff text read from stdin.
     *
     * @return array<string, string> - New-content ID by path, abbreviated as the patch wrote it. Deleted, moved-only and mode-only files have none.
     */
    private function newContentIds(string $patch): array
    {
        $parser = new UnifiedDiffParser();
        $contentIds = [];
        // Each `diff --git` line opens one file's section, and a hunk line never starts with that text.
        foreach (preg_split('/^(?=diff --git )/m', $patch) ?: [] as $section) {
            // Text before the first section, a section without an `index` line, or a deletion (all-zero new blob) records no new content.
            if (!str_starts_with($section, 'diff --git ')
                || preg_match('/^index [0-9a-f]+\.\.([0-9a-f]+)/m', $section, $index) !== 1
                || trim($index[1], '0') === '') {
                continue;
            }
            // Pair every surviving destination (including -U3 delete-only edits whose context hunks carry no added lines) with its new blob ID.
            foreach ($parser->parse($section, destinationsOnly: true)['files'] as $path) {
                $contentIds[$path] = $index[1];
            }
        }

        return $contentIds;
    }

    /**
     * Count the files that hold the content the patch records for them,
     * either on disk or in Git's index.
     *
     * @param string $repositoryRoot - Root of the Git repository holding the project.
     * @param string $directory - Directory the paths are read from, relative to the repository root and ending in a slash. Empty for the root.
     * @param array<string, string> $contentIds - New-content ID by path, for the files the patch edits or adds.
     *
     * @return int - Number of files matching their recorded content.
     */
    private function matchingPatchFilesIn(string $repositoryRoot, string $directory, array $contentIds): int
    {
        $expected = [];
        // Keep the files that exist, named from the repository root.
        foreach ($contentIds as $path => $contentId) {
            $file = $directory . $path;
            // Git reads one path per line and unquotes a line that starts with a quote, so those names cannot be sent.
            if (!str_contains($file, "\n") && !str_starts_with($file, '"') && is_file($repositoryRoot . '/' . $file)) {
                $expected[] = [$file, $contentId];
            }
        }
        // Without a file to hash, this directory offers no evidence.
        if ($expected === []) {
            return 0;
        }

        $files = array_column($expected, 0);
        $onDisk = $this->gitAnswers($repositoryRoot, ['hash-object', '--no-filters', '--stdin-paths'], $files);
        // A staged patch records content that Git's index still holds after the file is edited again, so ask for the staged copy too.
        $stagedNames = array_map(static fn(string $file): string => ':0:' . $file, $files);
        $staged = $this->gitAnswers($repositoryRoot, ['cat-file', '--batch-check=%(objectname)'], $stagedNames);
        $matching = 0;
        foreach ($expected as $position => [, $contentId]) {
            // The patch may abbreviate an ID, so compare only as many characters as it recorded.
            if (str_starts_with($onDisk[$position] ?? '', $contentId) || str_starts_with($staged[$position] ?? '', $contentId)) {
                $matching++;
            }
        }

        return $matching;
    }

    /**
     * Run a Git command that answers each line it is sent with one line of output.
     *
     * @param string $repositoryRoot - Root of the Git repository. Git reads the sent paths from here even when started in a subdirectory.
     * @param list<string> $arguments - Git subcommand and its options.
     * @param list<string> $questions - Lines to send, each without a newline.
     *
     * @return list<string> - Answers in input order. A nonzero Git exit, for example from an unreadable file, gives no answers.
     * @throws DiffException - When PHP cannot run the query to completion.
     */
    private function gitAnswers(string $repositoryRoot, array $arguments, array $questions): array
    {
        $process = $this->runGit(['git', ...$arguments], $repositoryRoot, implode("\n", $questions) . "\n");

        return $process->isSuccessful() ? (preg_split('/\r?\n/', trim($process->getOutput())) ?: []) : [];
    }

    /**
     * Runs the selected Git comparison and parses its changed paths and line ranges.
     * Working-tree mode also includes untracked, non-ignored files.
     *
     * @param string $projectRoot - Git working tree root the diff is computed inside.
     * @param string $mode - Which change set to diff: staged, unstaged, working-tree, or a base ref such as main.
     *
     * @return DiffResult - Active diff metadata; base is null for local modes and the requested ref otherwise.
     * @throws DiffException - When no working tree is found, a Git command fails, the ref is unsafe, or a staged file also has unstaged edits.
     */
    public function changedLines(string $projectRoot, string $mode): DiffResult
    {
        $this->ensureGitWorkTree($projectRoot);
        $command = $this->diffCommand($mode);
        $process = $this->runGit($command, $projectRoot);

        // If Git rejects the comparison or cannot run it, surface stderr so the user sees the reason;
        // when Git is silent, use a mode-specific fallback.
        if (!$process->isSuccessful()) {
            throw new DiffException(trim($process->getErrorOutput()) !== ''
                                        ? trim($process->getErrorOutput())
                                        : sprintf('Unable to compute git diff for mode "%s".', $mode));
        }

        $parsed      = (new UnifiedDiffParser())->parse($process->getOutput());
        $isLocalMode = in_array($mode, ['staged', 'unstaged', 'working-tree'], true);

        // Working-tree mode adds non-ignored files that are not yet added to Git.
        // Plain git diff HEAD omits them, which would show new code as falsely clean.
        if ($mode === 'working-tree') {
            $this->appendUntrackedFiles($projectRoot, $parsed['files'], $parsed['lines']);
        }

        // Analysis reads files from disk, so a staged file with unstaged edits would be scanned on lines the staged ranges do not describe.
        // The run stops with an error naming each such file instead of reporting a falsely clean result.
        if ($mode === 'staged') {
            $staged = $this->gitPathList($projectRoot, ['diff', '--cached', '--relative', '--name-only', '--no-renames', '-z', '--']);
            $unstaged = $this->gitPathList($projectRoot, ['diff', '--relative', '--name-only', '--no-renames', '-z', '--']);
            $deleted = $this->gitPathList($projectRoot, ['diff', '--cached', '--relative', '--name-only', '--no-renames', '--diff-filter=D', '-z', '--']);
            // A file removed from the index can already have a new, untracked replacement on disk.
            foreach ($deleted as $path) {
                $absolutePath = $projectRoot . DIRECTORY_SEPARATOR . $path;
                // A replacement, including a dangling symlink, makes the staged deletion disagree with the working tree.
                if (file_exists($absolutePath) || is_link($absolutePath)) {
                    $unstaged[] = $path;
                }
            }
            $diverged = array_values(array_intersect($staged, $unstaged));
            // Name every conflicting file so the user can stage its edits or choose a working-tree diff.
            if ($diverged !== []) {
                sort($diverged, SORT_STRING);
                throw new DiffException(sprintf(
                    'Staged diff cannot be checked against working-tree files because %s also has unstaged edits; stage or stash unstaged changes, or use --diff working-tree.',
                    implode(', ', $diverged),
                ));
            }
            // Keep staged paths even for changes with no text hunk, such as a mode change.
            foreach ($staged as $path) {
                $this->appendChangedFile($path, $parsed['files'], $parsed['lines']);
            }
            sort($parsed['files'], SORT_STRING);
            ksort($parsed['lines'], SORT_STRING);
        }

        // Local modes (staged/unstaged/working-tree) have no ref to name, so base stays null;
        // a base-ref run records the ref so the report can say exactly what it compared against.
        return new DiffResult(
            active:       true,
            mode:         $isLocalMode ? $mode : 'base-ref',
            base:         $isLocalMode ? null : $mode,
            changedLines: $parsed['lines'],
            changedFiles: $parsed['files'],
            message:      'Diff mode filters findings to changed lines when line ranges are available, otherwise to changed files.',
        );
    }

    /**
     * Includes untracked paths in working-tree scope while honoring Git's standard ignore rules.
     * Paths receive empty range lists so filtering treats each as a whole changed file.
     *
     * @param string $projectRoot - Working directory for Git's untracked-file listing.
     * @param list<string> $changedFiles - Receives previously unseen paths, then is sorted by path.
     * @param array<string, list<ChangedLineRange>> $changedLines - Receives empty buckets for new paths, then is sorted by key.
     *
     * @return void - Updates the caller's file list and range map in place.
     * @throws DiffException - When Git cannot list untracked files.
     */
    private function appendUntrackedFiles(string $projectRoot, array &$changedFiles, array &$changedLines): void
    {
        $process = $this->runGit(['git', 'ls-files', '--others', '--exclude-standard', '-z'], $projectRoot);

        // If Git cannot enumerate untracked files, stop rather than return a scope that silently omits new files.
        if (!$process->isSuccessful()) {
            throw new DiffException(trim($process->getErrorOutput()) !== ''
                                        ? trim($process->getErrorOutput())
                                        : 'Unable to list untracked files for working-tree diff mode.');
        }


        foreach (explode("\0", $process->getOutput()) as $filePath) {
            // The -z output ends in a trailing NUL, so the final split piece is empty; skip it rather
            // than register a phantom file with no real path.
            if ($filePath === '') {
                continue;
            }

            $this->appendChangedFile($filePath, $changedFiles, $changedLines);
        }

        sort($changedFiles, SORT_STRING);
        ksort($changedLines, SORT_STRING);
    }

    /**
     * Read Git's NUL-separated path list using the selected project as its origin.
     * @param string $projectRoot - Working directory for the repository comparison.
     * @param list<string> $arguments - Git subcommand and options that request NUL-terminated paths.
     * @return list<string> Paths relative to the selected project. An empty list means Git found no matching changes.
     * @throws DiffException - When Git cannot list the paths needed for the staged comparison.
     */
    private function gitPathList(string $projectRoot, array $arguments): array
    {
        $process = $this->runGit(['git', ...$arguments], $projectRoot);
        // A failed Git command cannot establish a clean staged diff. Return its diagnostic to the CLI.
        if (!$process->isSuccessful()) {
            throw new DiffException(trim($process->getErrorOutput()) ?: 'Unable to list paths for staged diff mode.');
        }

        $output = $process->getOutput();
        return $output === '' ? [] : explode("\0", substr($output, 0, -1));
    }

    /**
     * Refuses the comparison if Git cannot confirm that the selected directory belongs to a working tree.
     *
     * @param string $projectRoot - Directory to check before asking Git for changes.
     *
     * @return void - Returns normally only when Git reports that the directory is inside a working tree.
     * @throws DiffException - When the directory is outside a checkout or PHP cannot run Git.
     */
    private function ensureGitWorkTree(string $projectRoot): void
    {
        $process = $this->runGit(['git', 'rev-parse', '--is-inside-work-tree'], $projectRoot);


        if (!$process->isSuccessful() || trim($process->getOutput()) !== 'true') {
            throw new DiffException('Diff mode requires a git working tree.');
        }
    }

    /**
     * A process failure leaves the scope unknown. Both analyse and hook must refuse the comparison, even for a path lookup.
     *
     * @param list<string> $command     - Git executable and arguments.
     * @param string       $projectRoot - Directory Git resolves paths against.
     * @param string|null  $input       - Batch queries for Git, or null when no input is needed.
     *
     * @return Process - Git's response, including ordinary nonzero exits such as a directory outside a checkout.
     * @throws DiffException - When PHP cannot run the Git command to completion.
     */
    private function runGit(array $command, string $projectRoot, ?string $input = null): Process
    {
        try {
            return Subprocess::run($command, $projectRoot, $input);
        } catch (ExceptionInterface $exception) {
            throw new DiffException('Git comparison failed. ' . $exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Translates the user's --diff choice into the exact git diff argv to run - one fixed shape
     * per built-in scope, and a merge-base comparison for anything else, treated as a base ref.
     *
     * @param string $mode - The requested scope: staged, unstaged, working-tree, or a base ref like main handled by the default arm.
     *
     * @return list<string> - Git argv with zero-context hunks and rename detection; base refs are validated before insertion.
     */
    private function diffCommand(string $mode): array
    {
        // --unified=0 reports the exact changed-line ranges; --find-renames lets the parser
        // recognise moved paths and retain both path names.
        return match ($mode) {
            'staged' => ['git', 'diff', '--cached', ...self::PATCH_OPTIONS, '--'],
            'unstaged' => ['git', 'diff', ...self::PATCH_OPTIONS, '--'],
            'working-tree' => ['git', 'diff', ...self::PATCH_OPTIONS, 'HEAD', '--'],
            default => ['git', 'diff', '--merge-base', ...self::PATCH_OPTIONS, $this->validatedRef($mode), '--'],
        };
    }

    /**
     * Rejects empty refs, leading dashes, and characters outside the allowed ref-expression set.
     * Git receives an argv array; this guard prevents option injection without proving that the ref exists.
     *
     * @param string $ref - Caller-supplied ref expression; leading dashes and characters outside the allowlist are rejected.
     *
     * @return string - Input unchanged after the syntactic guard; Git still resolves and validates the ref.
     */
    private function validatedRef(string $ref): string
    {
        // Reject empty or option-like inputs and characters outside the ref-expression allowlist; Git
        // still resolves the accepted value and reports whether it names a usable revision.
        if ($ref === '' || str_starts_with($ref, '-') || preg_match('/^[A-Za-z0-9._\/@^~+-]+$/', $ref) !== 1) {
            throw new DiffException(sprintf('Diff base ref "%s" is not a safe git ref name.', $ref));
        }

        return $ref;
    }

    /**
     * Adds a non-null, previously unseen path and initializes its empty range bucket.
     * Existing paths retain their collected ranges; empty ranges allow whole-file filtering.
     *
     * @param string|null $filePath - Project-relative path to add; null or an existing path leaves both collections unchanged.
     * @param list<string> $changedFiles - List that receives the path only when it is new.
     * @param array<string, list<ChangedLineRange>> $changedLines - Range map; a newly added path receives an empty list.
     *
     * @return void - Updates both collections only for a new, non-null path.
     */
    private function appendChangedFile(?string $filePath, array &$changedFiles, array &$changedLines): void
    {


        if ($filePath === null || in_array($filePath, $changedFiles, true)) {
            return;
        }

        $changedFiles[]          = $filePath;
        $changedLines[$filePath] = [];
    }
}

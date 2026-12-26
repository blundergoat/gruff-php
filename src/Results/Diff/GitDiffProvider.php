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
     * Match line numbers to the source even when Git uses a text converter, colours or mnemonic prefixes.
     */
    public const PATCH_OPTIONS = [
        '--no-color', '--src-prefix=a/', '--dst-prefix=b/', '--relative', '--unified=0', '--no-ext-diff', '--no-textconv', '--find-renames',
    ];

    /**
     * Selects the changed paths and line ranges in the scanned package.
     * A plain patch uses package-relative paths. Git patches can use repository-relative paths or paths relative to the launch directory.
     *
     * @param string $projectRoot - Package selected for analysis, which may sit below the Git repository root.
     * @param string $patch - A Git diff, or a plain unified patch with package-relative paths. Empty selects no files.
     *
     * @return array{files: list<string>, lines: array<string, list<ChangedLineRange>>, introduced: list<string>}
     *     Changed paths, their ranges, and the paths a file is added, renamed or copied to, relative to the selected package.
     * @throws DiffException When the patch is malformed, a rebased path is ambiguous or a running Git query fails.
     */
    public function parseStdinPatch(string $projectRoot, string $patch): array
    {
        $parser = new UnifiedDiffParser();
        $parser->assertStdinPatch($patch);
        // Keep only surviving destination files so a saved `+++ /dev/null` deletion patch never selects an existing file on disk.
        $parsed = [...$parser->parse($patch, destinationsOnly: true), 'introduced' => $parser->introducedFiles($patch)];
        // Plain unified patches use package-relative paths. An empty patch needs no Git lookup.
        if ($parsed['files'] === [] || preg_match('/^diff --git /m', $patch) !== 1) {
            return $parsed;
        }

        $prefix = $this->repositoryPrefix($projectRoot);
        // Outside a checkout, the paths already describe the scan directory.
        if ($prefix === null) {
            return $parsed;
        }

        $repositoryRoot = $projectRoot . str_repeat('/..', substr_count($prefix, '/'));
        $launchPrefix = $this->launchDirectoryPrefix($repositoryRoot);
        $candidatePrefix = ($launchPrefix !== null && $launchPrefix !== '') ? $launchPrefix : $prefix;
        $allPatchFiles = $parser->parse($patch)['files'];
        // Treating a relative patch as repository-relative can select the wrong file or leave the package with nothing to scan.
        if ($candidatePrefix !== '' && $this->patchNamesFilesBelow(
            $repositoryRoot,
            $candidatePrefix,
            $patch,
            $allPatchFiles,
        )) {
            return $this->projectRepoPaths($parsed, $candidatePrefix, $prefix);
        }

        // At the repository root, the paths already describe the scan directory.
        if ($prefix === '') {
            return $parsed;
        }

        return $this->projectRepoPaths($parsed, '', $prefix);
    }

    /**
     * Rebases repository-relative or launch-directory-relative patch paths into the selected package.
     *
     * @param array{files: list<string>, lines: array<string, list<ChangedLineRange>>, introduced: list<string>} $parsed - Parsed patch destinations.
     * @param string $originPrefix - Slash-terminated directory inside the repository that `$parsed` paths are relative to, or empty for repo root.
     * @param string $projectPrefix - Slash-terminated selected package prefix inside the repository, or empty at repo root.
     *
     * @return array{files: list<string>, lines: array<string, list<ChangedLineRange>>, introduced: list<string>} - Destinations inside the package.
     */
    private function projectRepoPaths(array $parsed, string $originPrefix, string $projectPrefix): array
    {
        $files      = [];
        $lines      = [];
        $introduced = [];
        foreach ($parsed['files'] as $path) {
            $repoPath = $originPrefix . $path;
            // A similarly named file at the repository root or in a sibling package cannot select a local finding.
            if (str_starts_with($repoPath, $projectPrefix)) {
                $relative = substr($repoPath, strlen($projectPrefix));
                $files[] = $relative;
                $lines[$relative] = $parsed['lines'][$path];
                // A path the patch creates keeps that status under its package-relative name.
                if (in_array($path, $parsed['introduced'], true)) {
                    $introduced[] = $relative;
                }
            }
        }

        return ['files' => $files, 'lines' => $lines, 'introduced' => $introduced];
    }

    /**
     * A piped patch can still name repository paths when PHP cannot launch Git.
     *
     * @param string $projectRoot - Package selected for analysis.
     * @return string|null - Package prefix within the checkout, or null outside one.
     * @throws DiffException - If a Git query fails to complete.
     */
    private function repositoryPrefix(string $projectRoot): ?string
    {
        if (Subprocess::unavailableReason() === null) {
            $prefix = $this->runGit(['git', 'rev-parse', '--show-prefix'], $projectRoot);
            if ($prefix->isSuccessful()) {
                return rtrim($prefix->getOutput(), "\r\n");
            }
            // Only walk .git when the git binary could not launch (exit 127), never after Git itself refused (e.g. exit 128 ceiling/safe.directory).
            if ($prefix->getExitCode() !== 127) {
                return null;
            }
        }

        $prefix = '';
        $directory = realpath($projectRoot);
        while ($directory !== false) {
            // Linked worktrees have a .git file starting with `gitdir:`. Ordinary repositories have a .git/HEAD file.
            $dotGit = $directory . '/.git';
            $isWorktreeFile = is_file($dotGit) && !is_link($dotGit) && is_readable($dotGit)
                && str_starts_with((string) file_get_contents($dotGit, false, null, 0, 7), 'gitdir:');
            if ($isWorktreeFile || is_file($dotGit . '/HEAD')) {
                return $prefix;
            }
            if ($directory === dirname($directory)) {
                break;
            }
            $prefix = basename($directory) . '/' . $prefix;
            $directory = dirname($directory);
        }

        return null;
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
     * Infers whether Git used paths relative to the launch directory, as with `git diff --relative`.
     * Prefer the directory with more matching content IDs on disk or in the index. If neither has a match, count existing destinations.
     * Ties favour the repository root.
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
        $isBelowLaunchDirectory = fn(string $path): bool => $this->isCandidate($repositoryRoot, $launchPath . $path);
        // A repository-relative path rarely exists below the launch directory, so the usual default diff stops here without asking Git.
        $presentBelow = count(array_filter($paths, $isBelowLaunchDirectory));
        if ($presentBelow === 0) {
            return false;
        }

        $contentIds = $this->newContentIds($patch);
        // Even one content match outweighs filenames alone. Equal positive counts keep the repository root.
        $launchMatches = $this->matchingPatchFilesIn($repositoryRoot, $launchPath, $contentIds);
        $rootMatches   = $this->matchingPatchFilesIn($repositoryRoot, '', $contentIds);
        if ($launchMatches > 0 || $rootMatches > 0) {
            return $launchMatches > $rootMatches;
        }

        // A rename's old name or a deletion may coincidentally exist in the other directory.
        $destinations = (new UnifiedDiffParser())->parse($patch, destinationsOnly: true)['files'];
        return count(array_filter($destinations, $isBelowLaunchDirectory))
            > count(array_filter($destinations, fn(string $path): bool => $this->isCandidate($repositoryRoot, $path)));
    }

    /**
     * Only regular files inside the worktree can help identify the patch origin. Following a link could match a different file.
     *
     * @param string $root - Worktree root, which can contain parent directory segments.
     * @param string $file - Patch path relative to this root.
     *
     * @return bool - Whether this is a regular worktree file whose bytes can identify the patch.
     */
    private function isCandidate(string $root, string $file): bool
    {
        $directory = realpath($root);
        $path = $root . '/' . $file;
        $resolved = realpath($path);

        return $directory !== false && $resolved !== false && !is_link($path) && is_file($resolved)
            && str_starts_with($resolved, rtrim($directory, '/\\') . DIRECTORY_SEPARATOR);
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
            if (!str_contains($file, "\n") && !str_starts_with($file, '"') && $this->isCandidate($repositoryRoot, $file)) {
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
        if ($onDisk === [] && $staged === []) {
            return $this->matchingFilesOnDisk($repositoryRoot, $expected);
        }
        $matching = 0;
        foreach ($expected as $position => [$file, $contentId]) {
            // The patch may abbreviate an ID, so compare only as many characters as it recorded.
            $diskId = $onDisk[$position] ?? '';
            if (str_starts_with($diskId, $contentId) || str_starts_with($staged[$position] ?? '', $contentId)
                || $this->matchesNormalizedText($repositoryRoot, $file, $diskId, $contentId)) {
                $matching++;
            }
        }

        return $matching;
    }

    /**
     * Compare worktree bytes when Git cannot supply object IDs for a piped patch.
     *
     * @param string $root - Repository root.
     * @param list<array{string, string}> $expected - Candidate paths paired with destination object IDs.
     * @return int - Number of matching files.
     */
    private function matchingFilesOnDisk(string $root, array $expected): int
    {
        $matching = 0;
        foreach ($expected as [$file, $contentId]) {
            $path = $root . '/' . $file;
            if (!is_file($path) || is_link($path) || !is_readable($path)) {
                continue;
            }
            if ($this->streamMatchesBlobId($path, $contentId)) {
                $matching++;
            }
        }

        return $matching;
    }

    /**
     * Streams a regular file in bounded chunks to compare raw and LF-normalized Git blob hashes without loading large files into memory.
     *
     * @param string $path      - Regular worktree file path.
     * @param string $contentId - Expected abbreviated or full SHA-1/SHA-256 Git blob ID.
     *
     * @return bool - True when raw bytes (or LF-normalized non-binary CRLF bytes) match `$contentId`.
     */
    private function streamMatchesBlobId(string $path, string $contentId): bool
    {
        $size = filesize($path);
        $handle = $size === false ? false : fopen($path, 'rb');
        if ($size === false || $handle === false) {
            return false;
        }
        $sha1 = hash_init('sha1');
        $sha256 = hash_init('sha256');
        $header = 'blob ' . $size . "\0";
        hash_update($sha1, $header);
        hash_update($sha256, $header);
        $crlfCount = 0;
        $hasNul = false;
        $prevEndsCr = false;
        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            hash_update($sha1, $chunk);
            hash_update($sha256, $chunk);
            if (!$hasNul && str_contains($chunk, "\0")) {
                $hasNul = true;
            }
            if ($prevEndsCr && $chunk[0] === "\n") {
                $crlfCount++;
            }
            $crlfCount += substr_count($chunk, "\r\n");
            $prevEndsCr = str_ends_with($chunk, "\r");
        }
        if (str_starts_with(hash_final($sha1), $contentId) || str_starts_with(hash_final($sha256), $contentId)) {
            fclose($handle);
            return true;
        }
        if ($hasNul || $crlfCount === 0 || !rewind($handle)) {
            fclose($handle);
            return false;
        }
        return $this->streamMatchesNormalizedBlob($handle, $size - $crlfCount, $contentId);
    }

    /**
     * Re-reads an open non-binary CRLF file handle in bounded chunks, hashing with CRLF normalized to LF.
     *
     * @param resource $handle         - Open binary stream positioned at offset 0; closed before returning.
     * @param int      $normalizedSize - Byte length after removing the CR from each CRLF sequence.
     * @param string   $contentId      - Expected abbreviated or full SHA-1/SHA-256 Git blob ID.
     *
     * @return bool - True when the normalized SHA-1 or SHA-256 blob hash starts with `$contentId`.
     */
    private function streamMatchesNormalizedBlob($handle, int $normalizedSize, string $contentId): bool
    {
        $sha1 = hash_init('sha1');
        $sha256 = hash_init('sha256');
        $header = 'blob ' . $normalizedSize . "\0";
        hash_update($sha1, $header);
        hash_update($sha256, $header);
        $carryCr = false;
        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            if ($carryCr) {
                $chunk = "\r" . $chunk;
                $carryCr = false;
            }
            if (str_ends_with($chunk, "\r")) {
                $carryCr = true;
                $chunk = substr($chunk, 0, -1);
            }
            $normalized = str_replace("\r\n", "\n", $chunk);
            hash_update($sha1, $normalized);
            hash_update($sha256, $normalized);
        }
        if ($carryCr) {
            hash_update($sha1, "\r");
            hash_update($sha256, "\r");
        }
        fclose($handle);

        return str_starts_with(hash_final($sha1), $contentId) || str_starts_with(hash_final($sha256), $contentId);
    }

    /**
     * Git can record LF in a patch for a file checked out with CRLF. Compare that spelling without running clean filters.
     *
     * @param string $root - Worktree root for reading Git's line ending settings.
     * @param string $file - Relative path whose raw bytes and staged version both failed to match.
     * @param string $diskId - Full object ID from Git, identifying the repository's object format.
     * @param string $expected - Possibly abbreviated destination ID in the patch.
     *
     * @return bool - Whether normalizing CRLF alone accounts for the mismatch.
     */
    private function matchesNormalizedText(string $root, string $file, string $diskId, string $expected): bool
    {
        $path = $root . '/' . $file;
        if ($diskId === '' || !is_readable($path)) {
            return false;
        }
        // The raw bytes already failed to match, so a match here can only come from the LF spelling of a text file.
        if (!$this->streamMatchesBlobId($path, $expected)) {
            return false;
        }

        // A file marked -text or classified by Git as non-text (e.g. w/-text under text=auto) keeps its CRLF bytes intact.
        $lineEndings = $this->runGit(['git', '--literal-pathspecs', 'ls-files', '--cached', '--others', '--eol', '-z', '--', $file], $root);
        $attributes = explode("\t", $lineEndings->getOutput(), 2)[0];
        if ($attributes === '' || (!str_contains($attributes, 'w/crlf') && !str_contains($attributes, 'w/mixed'))
            || str_contains($attributes, 'attr/-text')) {
            return false;
        }
        $hasTextAttr = str_contains($attributes, 'attr/text') || str_contains($attributes, 'attr/eol=lf') || str_contains($attributes, 'attr/eol=crlf');
        $automatic = !$hasTextAttr || str_contains($attributes, 'attr/text=auto');
        // Unlike forced text/eol, text=auto and core.autocrlf leave existing CRLF in the index alone.
        if ($automatic && preg_match('/^i\/(?:crlf|mixed)\b/', $attributes) === 1) {
            return false;
        }
        if ($hasTextAttr) {
            return true;
        }

        $autoCrlfConfig = $this->runGit(['git', 'config', '--get', 'core.autocrlf'], $root);

        return in_array(strtolower(trim($autoCrlfConfig->getOutput())), ['true', 'input', 'yes', 'on', '1'], true);
    }

    /**
     * Run a Git command that answers each line it is sent with one line of output.
     *
     * @param string $repositoryRoot - Root of the Git repository. Git reads the sent paths from here even when started in a subdirectory.
     * @param list<string> $arguments - Git subcommand and its options.
     * @param list<string> $questions - Lines to send, each without a newline.
     *
     * @return list<string> - Answers in input order. Disabled subprocesses or a nonzero Git exit give no answers.
     * @throws DiffException - When PHP cannot run the query to completion.
     */
    private function gitAnswers(string $repositoryRoot, array $arguments, array $questions): array
    {
        if (Subprocess::unavailableReason() !== null) {
            return [];
        }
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
     * @throws DiffException - When no working tree is found, a Git command fails, the ref is unsafe, or a staged file has a merge conflict or unstaged edits.
     */
    public function changedLines(string $projectRoot, string $mode): DiffResult
    {
        $this->ensureGitWorkTree($projectRoot);
        $command    = $this->diffCommand($mode);
        $conflicted = $this->conflictedFiles($projectRoot, $mode);
        // Git compares a conflicted file with both sides at once, or only names it. Neither is a line patch, so that file is checked whole.
        if ($conflicted !== []) {
            $command = [...$command, '.', ...array_map(static fn(string $path): string => ':(exclude,literal)' . $path, $conflicted)];
        }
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

        foreach ($conflicted as $path) {
            $this->appendChangedFile($path, $parsed['files'], $parsed['lines']);
        }

        // Analysis reads files from disk, so a staged file with unstaged edits would be scanned on lines the staged ranges do not describe.
        // The run stops with an error naming each such file instead of reporting a falsely clean result.
        if ($mode === 'staged') {
            // Naming the folder stops Git 2.43 from crashing on `--cached --relative` while a file outside it has a merge conflict.
            $staged = $this->gitPathList($projectRoot, ['diff', '--cached', '--relative', '--name-only', '--no-renames', '-z', '--', '.']);
            $unstaged = $this->gitPathList($projectRoot, ['diff', '--relative', '--name-only', '--no-renames', '-z', '--']);
            $deleted = $this->gitPathList($projectRoot, ['diff', '--cached', '--relative', '--name-only', '--no-renames', '--diff-filter=D', '-z', '--', '.']);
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
        }
        sort($parsed['files'], SORT_STRING);
        ksort($parsed['lines'], SORT_STRING);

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
     * Lists files with an unresolved merge conflict. Editing a file does not resolve it; only `git add` or `git rm` does.
     *
     * @param string $projectRoot - Folder that the listed paths are relative to. Conflicts outside it are left out.
     * @param string $mode - Requested change set. Only staged and unstaged read the index, so any other mode lists nothing.
     *
     * @return list<string> - Conflicted paths in name order; empty when no merge is unfinished.
     * @throws DiffException - When a conflict remains in staged mode, or Git cannot list the files.
     */
    private function conflictedFiles(string $projectRoot, string $mode): array
    {
        if (!in_array($mode, ['staged', 'unstaged'], true)) {
            return [];
        }

        $conflicted = array_unique($this->gitPathList($projectRoot, ['diff', '--relative', '--name-only', '--diff-filter=U', '-z', '--']));
        sort($conflicted, SORT_STRING);
        // The index holds two or three versions of a conflicted file, so there is no staged version to check.
        if ($mode === 'staged' && $conflicted !== []) {
            throw new DiffException(sprintf(
                'staged changes cannot be checked while merge conflicts remain in %s; resolve and stage them, or use --diff unstaged',
                implode(', ', $conflicted),
            ));
        }

        return $conflicted;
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
            'staged' => ['git', 'diff', '--cached', ...self::PATCH_OPTIONS, '--', '.'],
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

<?php

declare(strict_types=1);

namespace GruffPhp\Results\Review;

use GruffPhp\Results\Diff\DiffException;
use GruffPhp\Support\PathHelper;
use GruffPhp\Support\Subprocess;
use RuntimeException;
use Symfony\Component\Process\Exception\ExceptionInterface;

/**
 * Makes a temporary checkout for branch review, including files excluded from release archives.
 * The caller removes the returned package with remove() after the comparison.
 */
final readonly class GitArchiveSnapshot
{
    /**
     * Checks out the base files with Git's native line-ending conversion, leaving staged edits alone.
     * A file that needs an external checkout filter makes the comparison unavailable.
     *
     * @param string       $projectRoot - Package directory in the working tree.
     * @param string       $ref         - Base ref to snapshot.
     * @param list<string> $paths       - Optional path filters. An empty list selects the whole package.
     *
     * @return string - Snapshot directory, empty when no requested path exists at the base ref.
     * @throws RuntimeException - When the temporary directories cannot be created or moved.
     * @throws DiffException - When the ref is unsafe or Git cannot produce the snapshot.
     */
    public function create(string $projectRoot, string $ref, array $paths = []): string
    {
        $ref      = $this->validatedRef($ref);
        $tempRoot = rtrim(sys_get_temp_dir(), '/') . '/gruff-review-' . bin2hex(random_bytes(6));

        if (!mkdir($tempRoot, 0700)) {
            throw new RuntimeException(sprintf('Unable to create review snapshot directory "%s".', $tempRoot));
        }

        try {
            // Mirror the package's location so Git can apply attributes from its parent directories.
            $prefix   = rtrim($this->git($projectRoot, ['rev-parse', '--show-prefix']), "\n");
            $checkout = $tempRoot . '/tree/';
            $package  = $checkout . $prefix;
            if (!mkdir($package, 0700, true)) {
                throw new RuntimeException(sprintf('Unable to create review package directory "%s".', $package));
            }

            // A destination prefix alone lets unstaged .gitattributes override the base ref's line endings and filters.
            $environment = [
                'GIT_DIR' => rtrim($this->git($projectRoot, ['rev-parse', '--absolute-git-dir']), "\n"),
                'GIT_WORK_TREE' => $checkout,
                'GIT_INDEX_FILE' => $tempRoot . '/index',
            ];
            $this->git($package, ['-c', 'core.splitIndex=false', 'read-tree', '--no-sparse-checkout', $ref], $environment);
            $files = $this->existingPathsInRef($projectRoot, $ref, $paths === [] ? ['.'] : $paths);
            $this->refuseExternalFilters($package, $environment, $files);
            $this->git($package, ['checkout-index', '-z', '--stdin'], $environment, $files);

            // Move only the finished package out of the directory that owns the index and any lock file.
            $snapshot = $tempRoot . '-snapshot';
            if (!rename($package, $snapshot)) {
                throw new RuntimeException(sprintf('Unable to move review snapshot to "%s".', $snapshot));
            }

            return $snapshot;
        } catch (ExceptionInterface $exception) {
            throw new DiffException('Git snapshot failed. ' . $exception->getMessage(), previous: $exception);
        } finally {
            $this->remove($tempRoot);
        }
    }

    /**
     * Refuse a selected path whose historical attributes name a configured checkout program.
     *
     * @param string $package - Package root inside the snapshot.
     * @param array<string, string> $environment - Private worktree and index holding the base revision.
     * @param string $files - NUL-separated package paths selected for checkout.
     * @return void - Allows native Git conversions when no external driver applies.
     * @throws DiffException When the checkout could invoke an external smudge or process filter.
     */
    private function refuseExternalFilters(string $package, array $environment, string $files): void
    {
        $keys = $this->git($package, ['config', '--null', '--name-only', '--list'], $environment);
        $drivers = [];
        foreach (explode("\0", $keys) as $key) {
            // Only smudge and process settings can launch a program during historical checkout.
            if (preg_match('/^filter\.(.+)\.(smudge|process)$/sD', $key, $match) === 1) {
                $drivers[$match[1]] = true;
            }
        }
        if ($drivers === [] || $files === '') {
            return;
        }
        $attributes = explode("\0", $this->git($package, ['check-attr', '--cached', '-z', '--stdin', 'filter'], $environment, $files));
        for ($index = 2; $index < count($attributes); $index += 3) {
            if (isset($drivers[$attributes[$index]])) {
                throw new DiffException('Cannot compare the base revision because a selected file uses an external Git smudge or process filter.');
            }
        }
    }

    /**
     * Runs a snapshot command and preserves Git's diagnostic for an unavailable comparison.
     *
     * @param string               $projectRoot - Package where Git resolves relative paths.
     * @param list<string>         $arguments   - Git subcommand and options.
     * @param array<string,string> $environment - Overrides for commands using the private index.
     * @param string|null          $input       - NUL-separated file names for a filtered checkout.
     *
     * @return string - Git output with path separators and whitespace preserved.
     * @throws DiffException - When Git exits unsuccessfully.
     * @throws ExceptionInterface - When PHP cannot complete the command.
     */
    private function git(string $projectRoot, array $arguments, array $environment = [], ?string $input = null): string
    {
        $process = Subprocess::run(['git', ...$arguments], $projectRoot, $input, environment: $environment);
        if (!$process->isSuccessful()) {
            $error = trim($process->getErrorOutput());
            throw new DiffException($error !== '' ? $error : 'Unable to check out the base ref for review.');
        }

        return $process->getOutput();
    }

    /**
     * Recursively deletes a snapshot directory, tolerating one that is already gone so cleanup can be called freely from any exit path.
     *
     * @param string $path - Snapshot directory path to remove.
     *
     * @return void - No cleanup is attempted when the path is not a directory.
     */
    public function remove(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $recursiveIteratorIterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        // Walk the tree depth-first (children before parents) so each directory is empty by the time it is removed.
        foreach ($recursiveIteratorIterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }

            $pathname = $file->getPathname();

            // isDir() is also true for a link to a folder. Only Windows deletes such a link with rmdir().
            if ($file->isDir() && (!$file->isLink() || PHP_OS_FAMILY === 'Windows')) {
                rmdir($pathname);
                continue;
            }

            unlink($pathname);
        }

        rmdir($path);
    }

    /**
     * Lists the project paths that exist at the base of a scoped comparison.
     *
     * @param string $projectRoot - Package directory used for package-relative paths.
     * @param string $ref - Base revision used to create the snapshot.
     *
     * @return array<string, true> - Paths eligible for an unchanged-parent lookup.
     */
    public function trackedPaths(string $projectRoot, string $ref): array
    {
        $paths = rtrim($this->existingPathsInRef($projectRoot, $this->validatedRef($ref), ['.']), "\0");

        return $paths === '' ? [] : array_fill_keys(explode("\0", $paths), true);
    }

    /**
     * Selects tracked files at the base ref so newly added paths leave an empty snapshot.
     *
     * @param string       $projectRoot - Working directory for the Git query.
     * @param string       $ref         - Base ref to query.
     * @param list<string> $paths       - Requested paths, which may include directories.
     *
     * @return string - NUL-separated package paths for checkout-index, empty if nothing matches.
     * @throws DiffException - When Git rejects the tree query.
     * @throws ExceptionInterface - When PHP cannot complete the query.
     */
    private function existingPathsInRef(string $projectRoot, string $ref, array $paths): string
    {
        $candidates = $this->normaliseSnapshotPaths($projectRoot, $paths);
        if ($candidates === []) {
            return '';
        }

        return $this->git($projectRoot, ['ls-tree', '-r', '-z', '--name-only', $ref, '--', ...$candidates]);
    }

    /**
     * Normalises the caller's path filters for Git, dropping absolute paths outside the project.
     * Relative traversal segments remain for Git to reject if they escape the tree.
     *
     * @param string       $projectRoot - Root that absolute inputs are made relative to; absolute paths outside it are dropped.
     * @param list<string> $paths - Caller path filters, absolute or relative, possibly with ./ prefixes.
     *
     * @return list<string> - Sorted, de-duplicated filters; empty when every input was blank or an absolute path outside the tree.
     */
    private function normaliseSnapshotPaths(string $projectRoot, array $paths): array
    {
        $root       = rtrim(PathHelper::canonical($projectRoot), '/');
        $normalised = [];

        // Normalise each requested path; only absolute paths are checked against the project root.
        foreach ($paths as $path) {
            $candidate = PathHelper::normalizeSeparators($path);
            if ($candidate === '') {
                continue;
            }

            // An absolute path has to be brought back inside the project root before git can use it.
            if (PathHelper::isAbsolute($candidate)) {
                $candidate = rtrim(PathHelper::canonical($candidate), '/');
                // Re-anchor it to the root: the root itself becomes "." and anything outside the tree is dropped.
                if ($candidate === $root) {
                    $candidate = '.';
                } elseif (str_starts_with($candidate, $root . '/')) {
                    $candidate = substr($candidate, strlen($root) + 1);
                } else {
                    continue;
                }
            }

            while (str_starts_with($candidate, './')) {
                $candidate = substr($candidate, 2);
            }

            $candidate                                        = rtrim($candidate, '/');
            // A path that emptied out collapses to ".", the whole-tree filter.
            $normalised[$candidate === '' ? '.' : $candidate] = $candidate === '' ? '.' : $candidate;
        }

        $paths = array_values($normalised);
        sort($paths, SORT_STRING);

        // Absolute paths outside the project root are dropped, not rejected, so empty can mean every input was out-of-tree.
        return $paths;
    }

    /**
     * Checks an untrusted ref against the argument allowlist before passing it separately to Git.
     * Empty values, leading dashes, and characters outside the allowlist are rejected.
     *
     * @param string $ref - Untrusted caller-supplied ref value to check before passing it to Git.
     *
     * @return string - Original ref after the allowlist check, for use as a separate Process argument.
     */
    private function validatedRef(string $ref): string
    {
        // Reject option-like values before passing the ref to Git.
        if ($ref === '' || str_starts_with($ref, '-') || preg_match('/^[A-Za-z0-9._\/@^~+-]+$/', $ref) !== 1) {
            throw new DiffException(sprintf('Git archive base ref "%s" is not a safe git ref name.', $ref));
        }



        return $ref;
    }
}

<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Review;

use GruffPhp\Results\Diff\DiffException;
use GruffPhp\Results\Review\GitArchiveSnapshot;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Covers temporary snapshots of committed Git trees for branch-review analysis.
 * Checks requested-path selection, dotted absolute paths and snapshots without files for absent paths.
 * Checks cleanup after a failure, removal of links, and unsafe-ref rejection.
 */
final class GitArchiveSnapshotTest extends TestCase
{
    /**
     * Each case runs in its own process with its own temporary folder, so it cannot see or delete the snapshots of other runs.
     *
     * @param string $function - Disabled function needed to run Git, or an empty string for none.
     * @param string $ref      - Git ref to take the snapshot from.
     * @param string $reason   - Text the error must contain.
     *
     * @return void - Checks the comparison diagnostic and cleanup of temporary snapshot files.
     */
    #[TestWith(['proc_close', 'HEAD', 'proc_close'])]
    #[TestWith(['stream_select', 'HEAD', 'stream_select'])]
    #[TestWith(['stream_set_blocking', 'HEAD', 'stream_set_blocking'])]
    #[TestWith(['', 'does-not-exist', 'does-not-exist'])]
    #[TestWith(['', 'HEAD', 'smudge'])]
    public function testFailedCreateLeavesNoSnapshot(string $function, string $ref, string $reason): void
    {
        $this->skipWhenGitIsUnavailable();
        $repo          = $this->repoWithBaseFiles();
        $temporaryRoot = $this->tempDir('gruff-snapshot-');
        try {
            if ($reason === 'smudge') {
                // Fail during checkout, after read-tree has created the private index.
                if (!is_dir($repo . '/.git/info')) {
                    mkdir($repo . '/.git/info');
                }
                file_put_contents($repo . '/.git/info/attributes', "src/Target.php filter=broken\n");
                $this->runGit($repo, 'config', 'filter.broken.smudge', 'false');
                $this->runGit($repo, 'config', 'filter.broken.required', 'true');
            }
            $index = file_get_contents($repo . '/.git/index');
            self::assertNotFalse($index);
            $probe = <<<'PHP'
                require 'vendor/autoload.php';
                try {
                    (new GruffPhp\Results\Review\GitArchiveSnapshot())->create($argv[1], $argv[2], ['src/Target.php']);
                } catch (GruffPhp\Results\Diff\DiffException $exception) {
                    echo $exception->getMessage();
                }
                PHP;
            $process = new Process([
                PHP_BINARY, '-d', 'disable_functions=' . $function, '-d', 'sys_temp_dir=' . $temporaryRoot, '-r', $probe, $repo, $ref,
            ], dirname(__DIR__, 2));
            $process->mustRun();
            self::assertStringContainsString($reason, $process->getOutput());
            self::assertSame($index, file_get_contents($repo . '/.git/index'));
            self::assertSame(['.', '..'], scandir($temporaryRoot));
        } finally {
            $this->removeDir($temporaryRoot);
            $this->removeDir($repo);
        }
    }

    /**
     * A commit can hold a link to a folder. Removing its snapshot must delete the link and keep the files it leads to.
     *
     * @return void - Asserts the snapshot is gone and the file outside it remains.
     */
    public function testRemoveDeletesLinkedFolderButKeepsItsFiles(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('The fixture uses POSIX links.');
        }
        $snapshotRoot = $this->tempDir('gruff-snapshot-');
        $outside      = $this->tempDir('gruff-snapshot-outside-');
        try {
            self::assertNotFalse(file_put_contents($outside . '/kept.php', '<?php'));
            self::assertTrue(mkdir($snapshotRoot . '/src'));
            self::assertTrue(symlink($outside, $snapshotRoot . '/src/linked'));

            (new GitArchiveSnapshot())->remove($snapshotRoot);

            self::assertDirectoryDoesNotExist($snapshotRoot);
            self::assertFileExists($outside . '/kept.php');
        } finally {
            $this->removeDir($snapshotRoot);
            $this->removeDir($outside);
        }
    }

    /**
     * Files left out of release archives still contribute findings on the base branch.
     *
     * @return void - Checks a single excluded file and a file under an excluded directory.
     */
    public function testCreateIncludesFilesAndDirectoriesMarkedExportIgnore(): void
    {
        $this->skipWhenGitIsUnavailable();
        $repo      = $this->repoWithBaseFiles();
        $snapshots = new GitArchiveSnapshot();

        try {
            $snapshot = $snapshots->create($repo, 'HEAD');
            self::assertFileExists($snapshot . '/src/Unrelated.php');
            self::assertFileExists($snapshot . '/big/Unrelated.txt');
        } finally {
            if (isset($snapshot)) {
                $snapshots->remove($snapshot);
            }
            $this->removeDir($repo);
        }
    }

    /**
     * A nested package needs paths relative to its own root and the parent attributes from the base ref.
     *
     * @param list<string> $paths - Optional package-relative paths from the review.
     *
     * @return void - Checks package contents, checkout line endings and separate staged and unstaged edits.
     */
    #[TestWith([[]])]
    #[TestWith([['Target.php', 'Added.php']])]
    public function testCreatePreservesNestedPackageAndProjectIndex(array $paths): void
    {
        $this->skipWhenGitIsUnavailable();
        $repo      = $this->repoWithBaseFiles();
        $snapshots = new GitArchiveSnapshot();

        try {
            $target = $repo . '/src/Target.php';
            file_put_contents($target, "<?php\nstaged();\n");
            $this->runGit($repo, 'add', 'src/Target.php');
            file_put_contents($target, "<?php\nunstaged();\n");
            // Only the checkout of HEAD should still use CRLF.
            file_put_contents($repo . '/.gitattributes', "src/Target.php text eol=lf\n");
            $index = file_get_contents($repo . '/.git/index');
            self::assertNotFalse($index);

            $snapshot = $snapshots->create($repo . '/src', 'HEAD', $paths);

            self::assertSame($index, file_get_contents($repo . '/.git/index'));
            self::assertSame("<?php\nunstaged();\n", file_get_contents($target));
            self::assertSame($paths === [] ? ['Target.php', 'Unrelated.php'] : ['Target.php'], $this->filesBelow($snapshot));
            self::assertSame("<?php\r\nfinal class Target {}\r\n", file_get_contents($snapshot . '/Target.php'));
        } finally {
            if (isset($snapshot)) {
                $snapshots->remove($snapshot);
            }
            $this->removeDir($repo);
        }
    }

    /**
     * Verify create copies only requested base paths.
     *
     * @return void - Asserts the target exists and the unrelated file and directory are absent.
     */
    public function testCreateArchivesOnlyRequestedBasePaths(): void
    {
        $this->skipWhenGitIsUnavailable();
        $repo               = $this->repoWithBaseFiles();
        $gitArchiveSnapshot = new GitArchiveSnapshot();
        $snapshotRoot       = null;

        try {
            $snapshotRoot = $gitArchiveSnapshot->create($repo, 'HEAD', ['src/Target.php']);

            self::assertFileExists($snapshotRoot . '/src/Target.php');
            self::assertFileDoesNotExist($snapshotRoot . '/src/Unrelated.php');
            self::assertDirectoryDoesNotExist($snapshotRoot . '/big');
        } finally {
            if ($snapshotRoot !== null) {
                $gitArchiveSnapshot->remove($snapshotRoot);
            }

            $this->removeDir($repo);
        }
    }

    /**
     * Verify a dotted absolute path selects the requested file without including its sibling.
     *
     * @return void - Asserts the target exists and the unrelated source file is absent.
     */
    public function testCreateCanonicalizesAbsoluteRequestedPaths(): void
    {
        $this->skipWhenGitIsUnavailable();
        $repo               = $this->repoWithBaseFiles();
        $gitArchiveSnapshot = new GitArchiveSnapshot();
        $snapshotRoot       = null;

        try {
            $dottedPath   = dirname($repo) . '/' . basename($repo) . '/../' . basename($repo) . '/src/Target.php';
            $snapshotRoot = $gitArchiveSnapshot->create($repo, 'HEAD', [$dottedPath]);

            self::assertFileExists($snapshotRoot . '/src/Target.php');
            self::assertFileDoesNotExist($snapshotRoot . '/src/Unrelated.php');
        } finally {
            if ($snapshotRoot !== null) {
                $gitArchiveSnapshot->remove($snapshotRoot);
            }

            $this->removeDir($repo);
        }
    }

    /**
     * Verify absent base paths yield a snapshot directory with no files.
     *
     * @return void - Asserts the returned directory exists and filesBelow() returns an empty list.
     */
    public function testCreateReturnsEmptySnapshotWhenRequestedPathsDoNotExistInBase(): void
    {
        $this->skipWhenGitIsUnavailable();
        $repo               = $this->repoWithBaseFiles();
        $gitArchiveSnapshot = new GitArchiveSnapshot();
        $snapshotRoot       = null;

        try {
            $snapshotRoot = $gitArchiveSnapshot->create($repo, 'HEAD', ['src/NewRisk.php']);

            self::assertDirectoryExists($snapshotRoot);
            self::assertSame([], $this->filesBelow($snapshotRoot));
        } finally {
            if ($snapshotRoot !== null) {
                $gitArchiveSnapshot->remove($snapshotRoot);
            }

            $this->removeDir($repo);
        }
    }

    /**
     * Provide unsafe ref cases for parameterized tests.
     *
     * @return array<string, array{string}> - Named rows containing one unsafe ref for the rejection test.
     */
    public static function unsafeRefProvider(): array
    {
        return [
            'no-renames option'  => ['--no-renames'],
            'upload-pack option' => ['--upload-pack=anything'],
            'leading hyphen ref' => ['-x'],
            'whitespace ref'     => ['feature branch'],
        ];
    }

    /**
     * Verify unsafe refs raise DiffException with the safe-ref validation message.
     *
     * @param string $ref - Unsafe git ref input.
     *
     * @return void - Asserts the safe-ref validation exception for each supplied ref.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeRefProvider')]
    public function testCreateRejectsUnsafeRefsBeforeArchiving(string $ref): void
    {
        $this->skipWhenGitIsUnavailable();
        $repo = $this->repoWithBaseFiles();

        try {
            self::expectException(DiffException::class);
            self::expectExceptionMessage('safe git ref name');

            (new GitArchiveSnapshot())->create($repo, $ref);
        } finally {
            $this->removeDir($repo);
        }
    }

    /**
     * Create a Git repository fixture with committed base files.
     *
     * @return string - absolute path to the committed repo root; the caller snapshots from it and owns teardown
     */
    private function repoWithBaseFiles(): string
    {
        $repo = $this->tempDir('gruff-snapshot-repo-');
        self::assertTrue(mkdir($repo . '/src', 0777, true));
        self::assertTrue(mkdir($repo . '/big', 0777, true));

        $this->runGit($repo, 'init');
        $this->runGit($repo, 'config', 'user.email', 'test@example.com');
        $this->runGit($repo, 'config', 'user.name', 'Gruff Test');

        file_put_contents($repo . '/src/Target.php', "<?php\nfinal class Target {}\n");
        file_put_contents($repo . '/src/Unrelated.php', "<?php\nfinal class Unrelated {}\n");
        file_put_contents($repo . '/big/Unrelated.txt', "not php\n");

        file_put_contents($repo . '/.gitattributes', "src/Unrelated.php export-ignore\nbig export-ignore\nsrc/Target.php text eol=crlf\n");
        $this->runGit($repo, 'add', '.gitattributes', 'src/Target.php', 'src/Unrelated.php', 'big/Unrelated.txt');
        $this->runGit($repo, 'commit', '-m', 'base');

        return $repo;
    }

    /**
     * List files below a temporary test directory.
     *
     * @param string $path - Directory root to scan; returned paths omit this root's temporary prefix.
     *
     * @return list<string> - file paths found under the root, relative to it and sorted ascending; empty when the dir holds no files
     */
    private function filesBelow(string $path): array
    {
        $files                     = [];
        $recursiveIteratorIterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
        );

        foreach ($recursiveIteratorIterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile()) {
                continue;
            }

            $files[] = substr($file->getPathname(), strlen(rtrim($path, '/')) + 1);
        }

        sort($files, SORT_STRING);

        return $files;
    }

    /**
     * Skip the current test when Git is unavailable.
     *
     * @return void - Marks the test skipped when git --version is unsuccessful.
     */
    private function skipWhenGitIsUnavailable(): void
    {
        $process = new Process(['git', '--version']);
        $process->run();

        if (!$process->isSuccessful()) {
            self::markTestSkipped('git is not available.');
        }
    }

    /**
     * Run a Git command in a fixture repository.
     *
     * @param string $cwd - Fixture repository in which the Git command runs.
     * @param string $args - Git subcommand and arguments passed after the executable.
     *
     * @return void - Asserts Git exits with code zero, using stderr as the failure message.
     */
    private function runGit(string $cwd, string ...$args): void
    {
        $process = new Process(array_merge(['git'], $args), $cwd);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    /**
     * Create a temporary directory for filesystem assertions.
     *
     * @param string $prefix - Prefix appended to the system temporary-directory path.
     *
     * @return string - Freshly created directory path; the caller owns it and must tear it down via removeDir().
     */
    private function tempDir(string $prefix): string
    {
        $path = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(6));

        self::assertTrue(mkdir($path));

        return $path;
    }

    /**
     * Remove a temporary directory tree.
     *
     * @param string $path - Temporary directory tree to remove; non-directory paths are ignored.
     *
     * @return void - Unlinks child symlinks and removes directories after their contents.
     */
    private function removeDir(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        self::assertIsArray($items);

        foreach ($items as $directoryEntry) {
            if ($directoryEntry === '.' || $directoryEntry === '..') {
                continue;
            }

            $child = $path . '/' . $directoryEntry;
            if (is_dir($child) && !is_link($child)) {
                $this->removeDir($child);
                continue;
            }

            unlink($child);
        }

        rmdir($path);
    }
}

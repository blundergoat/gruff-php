<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Diff;

use GruffPhp\Results\Diff\ChangedLineRange;
use GruffPhp\Results\Diff\DiffException;
use GruffPhp\Results\Diff\DiffFindingFilter;
use GruffPhp\Results\Diff\DiffResult;
use GruffPhp\Results\Diff\GitDiffProvider;
use GruffPhp\Results\Diff\UnifiedDiffParser;
use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Engine\Source\SourceFile;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Covers Git diff paths and ranges for edits, additions, deletions, renames, paths with spaces, and untracked files.
 * Checks local diff modes, merge-base comparisons, ignored-file exclusion, and unsafe-ref rejection.
 * Verifies hunk and symbol filtering, changed-file fallback, and inactive-diff passthrough.
 */
final class GitDiffProviderTest extends TestCase
{
    /**
     * @param string $function - Disabled PHP function needed by the Git path lookup, or an empty string to leave Git available.
     *
     * @return void - Checks empty, plain, launch-relative and repository-relative patches in a 32 MB process beside a 40 MB file of the same name.
     */
    private function assertStdinWithinMemoryLimit(string $function): void
    {
        $probe = <<<'PHP'
            require 'vendor/autoload.php';
            chdir($argv[1]);
            $provider = new GruffPhp\Results\Diff\GitDiffProvider();
            $patch = "--- a/app.php\n+++ b/app.php\n@@ -1 +1 @@\n-old\n+new\n";
            echo count($provider->parseStdinPatch(getcwd(), '')['files']), "\n";
            echo implode(',', $provider->parseStdinPatch(getcwd(), $patch)['files']), "\n";
            $id = hash('sha1', "blob 3\0new");
            $gitPatch = "diff --git a/app.php b/app.php\nindex 1111111..$id 100644\n" . $patch;
            echo implode(',', $provider->parseStdinPatch(getcwd(), $gitPatch)['files']), "\n";
            $rootPatch = str_replace('app.php', 'pkg/app.php', $gitPatch);
            echo implode(',', $provider->parseStdinPatch(getcwd(), $rootPatch)['files']), "\n";
            PHP;
        $root = $this->tempDir();
        try {
            // Git accepts a repository that has only these two directories and a HEAD file.
            mkdir($root . '/.git/objects', recursive: true);
            mkdir($root . '/.git/refs');
            file_put_contents($root . '/.git/HEAD', "ref: refs/heads/main\n");
            mkdir($root . '/pkg');
            file_put_contents($root . '/app.php', str_repeat("\0", 40 * 1024 * 1024));
            file_put_contents($root . '/pkg/app.php', 'new');
            $process = new Process([PHP_BINARY, '-d', 'memory_limit=32M', '-d', 'disable_functions=' . $function, '-r', $probe, $root . '/pkg'], dirname(__DIR__, 2));
            $process->mustRun();
            self::assertSame("0\napp.php\napp.php\napp.php\n", $process->getOutput());
        } finally {
            $this->removeDir($root);
        }
    }

    /**
     * Verify both kinds of staged-only metadata detect later worktree replacements.
     * @return void - Asserts both divergent paths appear in the refusal.
     */
    public function testStagedDeletionAndModeChangeDetectWorktreeReplacements(): void
    {
        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();
        try {
            $this->initialiseRepository($tempDir);
            $this->runGit($tempDir, 'rm', 'DeleteMe.php');
            file_put_contents($tempDir . '/DeleteMe.php', "<?php\n// replacement\n");
            $this->runGit($tempDir, 'update-index', '--chmod=+x', 'Example.php');
            file_put_contents($tempDir . '/Example.php', "<?php\n// unstaged\n");
            $this->expectException(DiffException::class);
            $this->expectExceptionMessage('DeleteMe.php, Example.php also has unstaged edits');
            (new GitDiffProvider())->changedLines($tempDir, 'staged');
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify a nested project uses the same relative names for Git and discovery.
     * @return void - Asserts that a sibling change is excluded and the nested path matches its line range.
     */
    public function testStagedPathsAreRelativeToTheSelectedPackage(): void
    {
        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();
        try {
            $this->initialiseRepository($tempDir);
            mkdir($tempDir . '/package');
            file_put_contents($tempDir . '/package/Inside.php', "<?php\necho 1;\n");
            file_put_contents($tempDir . '/Outside.php', "<?php\n");
            $this->runGit($tempDir, 'add', '.');
            $diff = (new GitDiffProvider())->changedLines($tempDir . '/package', 'staged');
            self::assertSame(['Inside.php'], $diff->changedFiles);
            self::assertSame(2, $diff->changedLines['Inside.php'][0]->endLine);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Use Git's repository-relative stdin paths when scanning a nested package that has a same-named file at the repository root.
     * A `git diff --relative` patch, whose paths start at the directory Git ran in, selects the same package file.
     *
     * @param string|null $function - Null exercises Git. A disabled function exercises filesystem resolution. An empty string tests Git under a memory limit.
     *
     * @return void - Checks the selected package file and line.
     */
    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['proc_open'])]
    #[TestWith(['proc_close'])]
    #[TestWith(['stream_select'])]
    #[TestWith(['stream_set_blocking'])]
    public function testStdinPatchUsesSelectedPackagePaths(?string $function): void
    {
        if ($function !== null) {
            $this->assertStdinWithinMemoryLimit($function);

            return;
        }

        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();
        try {
            $this->initialiseRepository($tempDir);
            mkdir($tempDir . '/package');
            $package = $tempDir . '/package';
            $plainPatch = "--- a/Inside.php\n+++ b/Inside.php\n@@ -1 +1 @@\n-old\n+new\n";
            $rootChange = "diff --git a/Inside.php b/Inside.php\n" . $plainPatch;
            $packageChange = str_replace(
                ['a/Inside.php', 'b/Inside.php', '@@ -1 +1 @@'],
                ['a/package/Inside.php', 'b/package/Inside.php', '@@ -9 +9 @@'],
                $rootChange,
            );
            $provider = new GitDiffProvider();
            $parsed = $provider->parseStdinPatch($package, $rootChange . $packageChange);

            self::assertSame(['Inside.php'], $parsed['files']);
            self::assertSame([9], array_column($parsed['lines']['Inside.php'], 'startLine'));
            self::assertSame([], $provider->parseStdinPatch($package, $rootChange)['files']);
            self::assertSame(['Inside.php'], $provider->parseStdinPatch($package, $plainPatch)['files']);
            $this->assertRelativeGitDiffSelectsPackageFile($tempDir, $package);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Permission changes, binary edits, empty additions and copies still select files without text hunks.
     * Removing the package prefix can reveal a drive prefix. Source discovery decides whether that name matters.
     *
     * @return void - Checks complete paths with spaces and Git quoting, and keeps a drive prefix after rebasing.
     */
    public function testMetadataOnlyPatchesSelectChangedFiles(): void
    {
        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();
        try {
            $this->runGit($tempDir, 'init');
            $this->runGit($tempDir, 'config', 'core.filemode', 'true');
            $package = $tempDir . '/package';
            $paths = ['a/Report b/Run.php', 'b/Wąż.php'];
            // The first name contains Git's path separator text; the second is C-quoted in a default patch.
            foreach ($paths as $path) {
                mkdir(dirname($package . '/' . $path), 0777, true);
                file_put_contents($package . '/' . $path, "<?php\n");
            }
            $this->runGit($package, 'add', '.');
            // Only the executable bit differs from the index. There are no +++ headers or text hunks.
            foreach ($paths as $path) {
                chmod($package . '/' . $path, 0755);
            }
            $provider = new GitDiffProvider();
            $patch = (new Process(['git', 'diff'], $package))->mustRun()->getOutput();
            $parsed = $provider->parseStdinPatch($package, $patch);
            self::assertSame($paths, $provider->changedLines($package, 'unstaged')->changedFiles);
            self::assertSame($paths, $parsed['files']);
            self::assertSame(array_fill_keys($paths, []), $parsed['lines']);

            // Stage the mode changes and a binary file to delete. Only the binary edit should select a surviving file.
            file_put_contents($package . '/' . $paths[1], "\0", FILE_APPEND);
            $this->runGit($package, 'add', '.');
            file_put_contents($package . '/' . $paths[0], "\0", FILE_APPEND);
            unlink($package . '/' . $paths[1]);
            $prefixes = ['--src-prefix=a/', '--dst-prefix=b/'];
            foreach ([$prefixes, [...$prefixes, '--binary'], ['--no-prefix']] as $options) {
                $binary = (new Process(['git', 'diff', ...$options], $package))->mustRun()->getOutput();
                $parsed = $provider->parseStdinPatch($package, $binary);
                self::assertSame([$paths[0]], $parsed['files']);
                self::assertSame([$paths[0] => []], $parsed['lines']);
            }

            // Git omits hunks for empty files. Only the addition leaves a file to scan.
            // The two cases use the empty blob IDs for SHA-1 and SHA-256 repositories.
            $emptyFile = "diff --git a/package/Empty.php b/package/Empty.php\nnew file mode 100644\nindex 0000000..e69de29\n";
            self::assertSame(['Empty.php'], $provider->parseStdinPatch($package, $emptyFile)['files']);
            $emptyDeletion = "diff --git a/package/Gone.php b/package/Gone.php\ndeleted file mode 100644\nindex 473a0f4..0000000\n";
            self::assertSame([], $provider->parseStdinPatch($package, $emptyDeletion)['files']);
            $copy = "diff --git a/package/Original.php b/package/New copy.php\nsimilarity index 100%\ncopy from package/Original.php\ncopy to package/New copy.php\n";
            self::assertSame(['New copy.php'], $provider->parseStdinPatch($package, $copy)['files']);

            self::assertSame(['a:b.bin'], $provider->parseStdinPatch($package, str_replace('Empty.php', 'a:b.bin', $emptyFile))['files']);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Validate every hunk and keep header-like source lines attached to their file.
     * @return void - Asserts the path and range of a complete hunk and must reject its truncated successor.
     */
    public function testStdinPatchChecksSubsequentHunkCounts(): void
    {
        $parser = new UnifiedDiffParser();
        $patch = "--- a/Table.php\n+++ b/Table.php\n@@ -1 +1 @@\n--- old\n+++ new\n";
        $parser->assertStdinPatch($patch);
        $parsed = $parser->parse($patch);
        self::assertSame(['Table.php'], $parsed['files']);
        self::assertSame(1, $parsed['lines']['Table.php'][0]->startLine);
        $this->expectException(DiffException::class);
        $this->expectExceptionMessage('Stdin did not contain a unified diff');
        $parser->assertStdinPatch($patch . "@@ -2,0 +2,1 @@\n");
    }

    /**
     * Accept Git's optional blank context marker and mail signature, while requiring every file section to finish.
     * @return void - Asserts the new-side range and a diagnostic for each incomplete tail.
     */
    public function testBlankContextAndTrailingFileSections(): void
    {
        $parser = new UnifiedDiffParser();
        $header = "--- a/Example.php\n+++ b/Example.php\n";
        // Git format-patch puts the commit message first, and its prose can look like a move.
        $patch = "Subject: [PATCH] layout\n\nrename from the old layout\nrename to Example.php\n\n" . $header . "@@ -1,2 +1,2 @@\n\n-old\n+new\n";
        $parser->assertStdinPatch($patch . "-- \n2.40.0\n");
        self::assertSame(['Example.php' => 2], array_map(static fn(array $ranges): int => $ranges[0]->startLine ?? 0, $parser->parse($patch)['lines']));
        // A completed first change must not hide a trailing incomplete hunk or file header.
        $metadataAfterFilePair = "diff --git a/Example.php b/Example.php\n" . $header . "new mode 100755\n";
        $incompleteSections = [
            $header . "@@ -4 +4 @@\n", $header, "diff --git a/Next b/Next\n",
            "\n+++ b/Other.php\n@@ -1 +1 @@\n-old\n+new\n", $metadataAfterFilePair,
        ];
        foreach ($incompleteSections as $incomplete) {
            try {
                $parser->assertStdinPatch($patch . $incomplete);
                self::fail('Accepted an incomplete patch section.');
            } catch (DiffException $exception) {
                self::assertStringContainsString('did not contain a unified diff', $exception->getMessage());
            }
        }
    }

    /**
     * Verify diff finding filter keeps only touched changed line findings.
     *
     * @return void - Asserts exactly one finding remains at the changed line.
     */
    public function testDiffFindingFilterKeepsOnlyTouchedChangedLineFindings(): void
    {
        $diffResult = new DiffResult(
            active:       true,
            mode:         'unstaged',
            base:         null,
            changedLines: ['src/Example.php' => [new ChangedLineRange(10, 12)]],
            changedFiles: ['src/Example.php'],
            message:      'test',
        );
        $findings   = [
            $this->finding('src/Example.php', 11),
            $this->finding('src/Example.php', 20),
            $this->finding('src/Other.php', 11),
        ];

        $filtered = (new DiffFindingFilter())->filter($findings, $diffResult);

        self::assertCount(1, $filtered);
        self::assertSame(11, $filtered[0]->line);
    }

    /**
     * Verify Git diff provider parses unstaged changed lines.
     *
     * @return void - Asserts an active diff for Example.php with nonempty changed ranges.
     */
    public function testGitDiffProviderParsesUnstagedChangedLines(): void
    {
        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();

        try {
            $this->runGit($tempDir, 'init');
            $this->runGit($tempDir, 'config', 'user.email', 'test@example.com');
            $this->runGit($tempDir, 'config', 'user.name', 'Gruff Test');
            file_put_contents($tempDir . '/Example.php', "<?php\n\nfinal class Example\n{\n    public function value(): int\n    {\n        return 1;\n    }\n}\n");
            $this->runGit($tempDir, 'add', 'Example.php');
            $this->runGit($tempDir, 'commit', '-m', 'initial');

            file_put_contents($tempDir . '/Example.php', "<?php\n\nfinal class Example\n{\n    public function value(): int\n    {\n        return 2;\n    }\n}\n");

            $diff = (new GitDiffProvider())->changedLines($tempDir, 'unstaged');

            self::assertTrue($diff->active);
            self::assertSame(['Example.php'], $diff->changedFiles);
            self::assertNotSame([], $diff->rangesFor('Example.php'));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify Git diff provider parses staged, working-tree, and base-ref modes.
     *
     * @return void - Asserts mode metadata, changed-file membership, and empty ranges for the staged deletion.
     */
    public function testGitDiffProviderParsesModesAndDeletedFiles(): void
    {
        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();

        try {
            $this->initialiseRepository($tempDir);
            file_put_contents($tempDir . '/Example.php', "<?php\n\nfinal class Example\n{\n    public function value(): int\n    {\n        return 2;\n    }\n}\n");
            file_put_contents($tempDir . '/Added.php', "<?php\nfinal class Added {}\n");
            unlink($tempDir . '/DeleteMe.php');
            $this->runGit($tempDir, 'add', '-A');

            $staged = (new GitDiffProvider())->changedLines($tempDir, 'staged');

            self::assertSame('staged', $staged->mode);
            self::assertNull($staged->base);
            self::assertSame(['Added.php', 'DeleteMe.php', 'Example.php'], $staged->changedFiles);
            self::assertSame([], $staged->rangesFor('DeleteMe.php'));
            self::assertNotSame([], $staged->rangesFor('Added.php'));
            self::assertNotSame([], $staged->rangesFor('Example.php'));

            $this->runGit($tempDir, 'commit', '-m', 'second');
            file_put_contents($tempDir . '/Example.php', "<?php\n\nfinal class Example\n{\n    public function value(): int\n    {\n        return 3;\n    }\n}\n");

            // Terminal settings must not hide tracked edits from the working-tree or revision comparison.
            $this->runGit($tempDir, 'config', 'color.ui', 'always');
            $this->runGit($tempDir, 'config', 'diff.mnemonicPrefix', 'true');
            $workingTree = (new GitDiffProvider())->changedLines($tempDir, 'working-tree');
            $baseRef     = (new GitDiffProvider())->changedLines($tempDir, 'HEAD~1');

            self::assertSame('working-tree', $workingTree->mode);
            self::assertSame(['Example.php'], $workingTree->changedFiles);
            self::assertSame('base-ref', $baseRef->mode);
            self::assertSame('HEAD~1', $baseRef->base);
            self::assertContains('Added.php', $baseRef->changedFiles);
            self::assertContains('DeleteMe.php', $baseRef->changedFiles);
            self::assertContains('Example.php', $baseRef->changedFiles);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify staged mode refuses a staged file that was edited again without staging.
     *
     * @return void - Asserts DiffException naming Example.php as having unstaged edits.
     */
    public function testGitDiffProviderRefusesStagedFileWithUnstagedEdits(): void
    {
        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();

        try {
            $this->initialiseRepository($tempDir);
            file_put_contents($tempDir . '/Example.php', "<?php\n\nfinal class Example\n{\n    public function value(): int\n    {\n        return 2;\n    }\n}\n");
            $this->runGit($tempDir, 'add', 'Example.php');
            file_put_contents($tempDir . '/Example.php', "<?php\n// unstaged\n\nfinal class Example\n{\n    public function value(): int\n    {\n        return 2;\n    }\n}\n");

            $this->expectException(DiffException::class);
            $this->expectExceptionMessage('because Example.php also has unstaged edits');

            (new GitDiffProvider())->changedLines($tempDir, 'staged');
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify staged mode still runs when only a file outside the staged set has unstaged edits.
     *
     * @return void - Asserts the staged diff lists only Example.php, with changed ranges.
     */
    public function testGitDiffProviderAllowsUnstagedEditInAnotherFile(): void
    {
        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();

        try {
            $this->initialiseRepository($tempDir);
            file_put_contents($tempDir . '/Example.php', "<?php\n\nfinal class Example\n{\n    public function value(): int\n    {\n        return 2;\n    }\n}\n");
            $this->runGit($tempDir, 'add', 'Example.php');
            file_put_contents($tempDir . '/DeleteMe.php', "<?php\n// unstaged\nfinal class DeleteMe {}\n");

            $staged = (new GitDiffProvider())->changedLines($tempDir, 'staged');

            self::assertSame(['Example.php'], $staged->changedFiles);
            self::assertNotSame([], $staged->rangesFor('Example.php'));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Working tree mode includes untracked files unless Git ignores them. Source discovery decides whether an unusual name matters.
     *
     * @return void - Checks empty ranges for the new file, exclusion of the ignored file and a drive prefix kept on POSIX.
     */
    public function testGitDiffProviderWorkingTreeIncludesUntrackedFiles(): void
    {
        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();

        try {
            $this->initialiseRepository($tempDir);
            file_put_contents($tempDir . '/NewFile.php', "<?php\nfinal class NewFile {}\n");
            file_put_contents($tempDir . '/ignored.php', "<?php\nfinal class Ignored {}\n");
            file_put_contents($tempDir . '/.gitignore', "ignored.php\n");

            $diff = (new GitDiffProvider())->changedLines($tempDir, 'working-tree');

            self::assertContains('NewFile.php', $diff->changedFiles);
            self::assertNotContains('ignored.php', $diff->changedFiles);
            self::assertSame([], $diff->rangesFor('NewFile.php'));

            if (DIRECTORY_SEPARATOR === '/') {
                file_put_contents($tempDir . '/a:b.bin', '');
                self::assertContains('a:b.bin', (new GitDiffProvider())->changedLines($tempDir, 'working-tree')->changedFiles);
            }
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify Git diff provider parses paths with spaces.
     *
     * @return void - Asserts the spaced path is preserved and has nonempty changed ranges.
     */
    public function testGitDiffProviderParsesPathsWithSpaces(): void
    {
        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();

        try {
            $this->runGit($tempDir, 'init');
            $this->runGit($tempDir, 'config', 'user.email', 'test@example.com');
            $this->runGit($tempDir, 'config', 'user.name', 'Gruff Test');
            file_put_contents($tempDir . '/a b.php', "<?php\nfinal class SpacePath { public function value(): int { return 1; } }\n");
            $this->runGit($tempDir, 'add', 'a b.php');
            $this->runGit($tempDir, 'commit', '-m', 'initial');
            file_put_contents($tempDir . '/a b.php', "<?php\nfinal class SpacePath { public function value(): int { return 2; } }\n");

            $diff = (new GitDiffProvider())->changedLines($tempDir, 'working-tree');

            self::assertSame(['a b.php'], $diff->changedFiles);
            self::assertNotSame([], $diff->rangesFor('a b.php'));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify Git diff provider includes rename-only source and destination files.
     *
     * @return void - Asserts both rename paths are listed with empty changed ranges.
     */
    public function testGitDiffProviderIncludesRenameOnlyFiles(): void
    {
        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();

        try {
            $this->initialiseRepository($tempDir);
            $this->runGit($tempDir, 'mv', 'Example.php', 'Renamed.php');

            $diff = (new GitDiffProvider())->changedLines($tempDir, 'working-tree');

            self::assertSame(['Example.php', 'Renamed.php'], $diff->changedFiles);
            self::assertSame([], $diff->rangesFor('Example.php'));
            self::assertSame([], $diff->rangesFor('Renamed.php'));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify base-ref diffs use merge-base scope instead of base tip scope.
     *
     * @return void - Asserts the feature file is included and the main-only file is excluded.
     */
    public function testGitDiffProviderUsesMergeBaseForBaseRefs(): void
    {
        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();

        try {
            $this->runGit($tempDir, 'init');
            $this->runGit($tempDir, 'config', 'user.email', 'test@example.com');
            $this->runGit($tempDir, 'config', 'user.name', 'Gruff Test');
            $this->runGit($tempDir, 'branch', '-M', 'main');
            file_put_contents($tempDir . '/Common.php', "<?php\nfinal class Common {}\n");
            $this->runGit($tempDir, 'add', 'Common.php');
            $this->runGit($tempDir, 'commit', '-m', 'base');
            $this->runGit($tempDir, 'checkout', '-b', 'feature');
            file_put_contents($tempDir . '/Feature.php', "<?php\nfinal class Feature {}\n");
            $this->runGit($tempDir, 'add', 'Feature.php');
            $this->runGit($tempDir, 'commit', '-m', 'feature');
            $this->runGit($tempDir, 'checkout', 'main');
            file_put_contents($tempDir . '/MainOnly.php', "<?php\nfinal class MainOnly {}\n");
            $this->runGit($tempDir, 'add', 'MainOnly.php');
            $this->runGit($tempDir, 'commit', '-m', 'main only');
            $this->runGit($tempDir, 'checkout', 'feature');

            $diff = (new GitDiffProvider())->changedLines($tempDir, 'main');

            self::assertContains('Feature.php', $diff->changedFiles);
            self::assertNotContains('MainOnly.php', $diff->changedFiles);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify diff finding filter uses changed files when line ranges are unavailable.
     *
     * @return void - Asserts only the finding in the changed file remains when its ranges are empty.
     */
    public function testDiffFindingFilterFallsBackToChangedFiles(): void
    {
        $diffResult = new DiffResult(
            active:       true,
            mode:         'staged',
            base:         null,
            changedLines: ['src/Example.php' => []],
            changedFiles: ['src/Example.php'],
            message:      'test',
        );
        $findings   = [
            $this->finding('src/Example.php', 20),
            $this->finding('src/Other.php', 20),
        ];

        $filtered = (new DiffFindingFilter())->filter($findings, $diffResult);

        self::assertCount(1, $filtered);
        self::assertSame('src/Example.php', $filtered[0]->filePath);
    }

    /**
     * Verify inactive diff leaves findings unchanged.
     *
     * @return void - Asserts an inactive diff returns the original findings unchanged.
     */
    public function testDiffFindingFilterLeavesInactiveDiffUnchanged(): void
    {
        $findings = [$this->finding('src/Example.php', 20)];

        self::assertSame($findings, (new DiffFindingFilter())->filter($findings, DiffResult::inactive()));
    }

    /**
     * Pin method, constant, property and enum-case ownership when the changed line lies inside a declaration.
     *
     * @param int       $changedLine - Line selected by the hook.
     * @param list<int> $expected    - Finding anchors that belong to the edited declaration.
     *
     * @return void - Verifies retained member and class anchors and the corresponding suppression count.
     */
    #[TestWith([11, [2, 9]])]
    #[TestWith([14, [2, 13]])]
    #[TestWith([17, [2, 16]])]
    #[TestWith([21, [21]])]
    public function testSymbolScopeKeepsFindingsOnTheEditedDeclarationAndItsClass(int $changedLine, array $expected): void
    {
        $path = 'src/Example.php';
        $unit = $this->analysisUnit($path, $this->symbolScopeSource());
        $diff = new DiffResult(
            active:       true,
            mode:         'explicit-ranges',
            base:         null,
            changedLines: [$path => [new ChangedLineRange($changedLine, $changedLine)]],
            changedFiles: [$path],
            message:      'test',
        );
        $findings = array_map(fn(int $line): Finding => $this->finding($path, $line), [2, 4, 9, 13, 16, 21, 22]);
        $result   = (new DiffFindingFilter())->apply($findings, $diff, [$unit], DiffFindingFilter::SCOPE_SYMBOL);

        self::assertSame($expected, array_map(static fn(Finding $finding): ?int => $finding->line, $result->findings));
        self::assertSame(count($findings) - count($expected), $result->suppressedCount);
    }

    /**
     * Verify hunk scope drops a signature finding when only its method body changes.
     *
     * @return void - Asserts no findings remain and one finding is suppressed.
     */
    public function testDiffFindingFilterHunkScopeExcludesSignatureFindingForChangedBody(): void
    {
        $unit       = $this->analysisUnit('src/Example.php', $this->symbolScopeSource());
        $diffResult = new DiffResult(
            active:       true,
            mode:         'explicit-ranges',
            base:         null,
            changedLines: ['src/Example.php' => [new ChangedLineRange(11, 11)]],
            changedFiles: ['src/Example.php'],
            message:      'test',
        );

        $result = (new DiffFindingFilter())->apply(
            [$this->finding('src/Example.php', 9)],
            $diffResult,
            [$unit],
            DiffFindingFilter::SCOPE_HUNK,
        );

        self::assertSame([], $result->findings);
        self::assertSame(1, $result->suppressedCount);
    }

    /**
     * Verify symbol scope retains an if-block finding when another statement in the same method changes.
     *
     * @return void - Asserts the finding inside the unchanged if block remains with zero suppressions.
     */
    public function testDiffFindingFilterSymbolScopeUsesOwningMethodNotControlFlowBlock(): void
    {
        $unit       = $this->analysisUnit('src/Example.php', $this->controlFlowScopeSource());
        $diffResult = new DiffResult(
            active:       true,
            mode:         'explicit-ranges',
            base:         null,
            changedLines: ['src/Example.php' => [new ChangedLineRange(9, 9)]],
            changedFiles: ['src/Example.php'],
            message:      'test',
        );

        $result = (new DiffFindingFilter())->apply(
            [$this->finding('src/Example.php', 7)],
            $diffResult,
            [$unit],
            DiffFindingFilter::SCOPE_SYMBOL,
        );

        self::assertCount(1, $result->findings);
        self::assertSame(7, $result->findings[0]->line);
        self::assertSame(0, $result->suppressedCount);
    }

    /**
     * Provide unified-diff parser cases for changed-line range assertions.
     *
     * @return array<string, array{string, int, int}> - patch text plus the expected start and end line.
     */
    public static function unifiedDiffPatchProvider(): array
    {
        return [
            'added lines' => [
                <<<'PATCH'
diff --git a/src/Example.php b/src/Example.php
--- a/src/Example.php
+++ b/src/Example.php
@@ -10,0 +11,2 @@
+        $value = 1;
+        echo $value;
PATCH,
                11,
                12,
            ],
            'context lines ignored' => [
                <<<'PATCH'
diff --git a/src/Example.php b/src/Example.php
--- a/src/Example.php
+++ b/src/Example.php
@@ -10,3 +10,3 @@
         $before = 1;
-        $value = 1;
+        $value = 2;
         $after = 3;
PATCH,
                11,
                11,
            ],
            'deletion-only anchor' => [
                <<<'PATCH'
diff --git a/src/Example.php b/src/Example.php
--- a/src/Example.php
+++ b/src/Example.php
@@ -20,2 +20,0 @@
-        $old = 1;
-        $gone = 2;
PATCH,
                20,
                20,
            ],
        ];
    }

    /**
     * Verify unified diff parsing exposes changed files and ranges, including deletion-only anchors.
     *
     * @param string $patch - Unified diff patch text.
     * @param int    $expectedStart - Expected range start line.
     * @param int    $expectedEnd - Expected range end line.
     *
     * @return void - Asserts the changed path and one range with the supplied start and end.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unifiedDiffPatchProvider')]
    public function testUnifiedDiffParserParsesChangedLineRanges(string $patch, int $expectedStart, int $expectedEnd): void
    {
        $parsed = (new UnifiedDiffParser())->parse($patch);

        self::assertSame(['src/Example.php'], $parsed['files']);
        self::assertCount(1, $parsed['lines']['src/Example.php'] ?? []);
        self::assertSame(['start' => $expectedStart, 'end' => $expectedEnd], $parsed['lines']['src/Example.php'][0]->toArray());
    }

    /**
     * Verify Git diff provider reports non Git directory.
     *
     * @return void - Asserts DiffException with the working-tree-required message for a non-repository directory.
     */
    public function testGitDiffProviderReportsNonGitDirectory(): void
    {
        $tempDir = $this->tempDir();

        try {
            $this->expectException(DiffException::class);
            $this->expectExceptionMessage('Diff mode requires a git working tree.');

            (new GitDiffProvider())->changedLines($tempDir, 'unstaged');
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Provide unsafe diff mode cases for parameterized tests.
     *
     * @return array<string, array{string}> - dataset keyed by case label, each row holding one ref the provider must reject as unsafe
     */
    public static function unsafeDiffModeProvider(): array
    {
        return [
            'no-renames option'  => ['--no-renames'],
            'upload-pack option' => ['--upload-pack=anything'],
            'leading hyphen ref' => ['-x'],
            'whitespace ref'     => ['feature branch'],
        ];
    }

    /**
     * Verify Git diff provider rejects unsafe base refs.
     *
     * @param string $mode - Unsafe diff mode argument.
     *
     * @return void - Asserts each supplied unsafe ref raises DiffException with a safe-ref message.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeDiffModeProvider')]
    public function testGitDiffProviderRejectsUnsafeBaseRefs(string $mode): void
    {
        $this->skipWhenGitIsUnavailable();
        $tempDir = $this->tempDir();

        try {
            $this->runGit($tempDir, 'init');

            self::expectException(DiffException::class);
            self::expectExceptionMessage('safe git ref name');

            (new GitDiffProvider())->changedLines($tempDir, $mode);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Build a finding fixture for assertions.
     *
     * @param string $filePath - Reported path assigned to the fixture for file-membership checks.
     * @param int    $line - Reported location assigned to the fixture for range-overlap checks.
     *
     * @return Finding - an advisory missing-phpdoc finding fixed at the given path and line for filter assertions
     */
    private function finding(string $filePath, int $line): Finding
    {
        return new Finding(
            ruleId:     'docs.missing-phpdoc',
            message:    'Example finding.',
            filePath:   $filePath,
            line:       $line,
            severity:   Severity::Advisory,
            pillar:     Pillar::Documentation,
            tier:       RuleTier::V01,
            confidence: Confidence::High,
        );
    }

    /**
     * Build an analysis unit fixture for changed-region filtering assertions.
     *
     * @param string $displayPath - Reporting path the parsed unit should carry in findings.
     * @param string $source - PHP source the fixture unit is parsed from.
     *
     * @return AnalysisUnit - the unit parsed from the source, reported under the supplied display path
     */
    private function analysisUnit(string $displayPath, string $source): AnalysisUnit
    {
        $path = tempnam(sys_get_temp_dir(), 'gruff-unit-');
        self::assertIsString($path);
        file_put_contents($path, $source);

        try {
            return (new PhpFileParser())->parse(new SourceFile($path, $displayPath));
        } finally {
            unlink($path);
        }
    }

    /**
     * Provide distinct declarations with multiline bodies and initializers for range selection.
     *
     * @return string - PHP source declaring one edited and one untouched sibling method for scope filtering
     */
    private function symbolScopeSource(): string
    {
        return <<<'PHP'
<?php
final class Example
{
    public function unchanged(): void
    {
        echo 'old';
    }

    public function changed(): void
    {
        echo 'new';
    }
    public const DEFAULTS = [
        1,
    ];
    public array $values = [
        2,
    ];
}
enum Mode: string {
    case Fast = 'fast';
    case Slow = 'slow';
}
PHP;
    }

    /**
     * Provide nested control flow for testing method-wide symbol scope.
     *
     * @return string - PHP source with a finding inside an if block and an edit elsewhere in the same method
     */
    private function controlFlowScopeSource(): string
    {
        return <<<'PHP'
<?php
final class Example
{
    public function changed(): void
    {
        if (true) {
            echo 'old';
        }
        echo 'new';
    }
}
PHP;
    }

    /**
     * Skip the current test when Git is unavailable.
     *
     * @return void - Skips the test when the Git version probe exits unsuccessfully.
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
     * Create a temporary directory for filesystem assertions.
     *
     * @return string - absolute path to a freshly created, unique temporary directory for a fixture repository
     */
    private function tempDir(): string
    {
        $path = sys_get_temp_dir() . '/gruff-diff-' . bin2hex(random_bytes(6));

        self::assertTrue(mkdir($path));

        return $path;
    }

    /**
     * Run a Git command in a fixture repository.
     *
     * @param string $cwd - Fixture repository in which Git runs.
     * @param string $args - Arguments appended after the git executable.
     *
     * @return void - Asserts Git exits successfully, using stderr as the failure message.
     */
    private function runGit(string $cwd, string ...$args): void
    {
        $process = new Process(array_merge(['git'], $args), $cwd);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    /**
     * Initialise a repository with two committed PHP files.
     *
     * @param string $tempDir - Existing directory to initialise as the Git fixture repository.
     *
     * @return void - Creates and commits Example.php and DeleteMe.php, asserting each Git command succeeds.
     */
    private function initialiseRepository(string $tempDir): void
    {
        $this->runGit($tempDir, 'init');
        $this->runGit($tempDir, 'config', 'user.email', 'test@example.com');
        $this->runGit($tempDir, 'config', 'user.name', 'Gruff Test');
        file_put_contents($tempDir . '/Example.php', "<?php\n\nfinal class Example\n{\n    public function value(): int\n    {\n        return 1;\n    }\n}\n");
        file_put_contents($tempDir . '/DeleteMe.php', "<?php\nfinal class DeleteMe {}\n");
        $this->runGit($tempDir, 'add', 'Example.php', 'DeleteMe.php');
        $this->runGit($tempDir, 'commit', '-m', 'initial');
    }

    /**
     * Assert that a `git diff --relative` patch selects the package's file from the package and from its subfolder.
     * The repository root holds a same-named file, so the path alone cannot say which file a patch means.
     *
     * @param string $repository - Fixture repository root.
     * @param string $package - Nested package directory inside the repository.
     *
     * @return void - Asserts the selected paths and the package's changed line, then restores the launch directory.
     */
    private function assertRelativeGitDiffSelectsPackageFile(string $repository, string $package): void
    {
        mkdir($package . '/src');
        mkdir($repository . '/src');
        file_put_contents($repository . '/src/Inside.php', "<?php\n");
        file_put_contents($package . '/src/Inside.php', "<?php\n\n\n");
        $this->runGit($repository, 'add', '.');
        // The root edit lands on line 2 and the package edit on line 4, so a selected range shows which file the patch was read as.
        file_put_contents($repository . '/src/Inside.php', "// root edit\n", FILE_APPEND);
        file_put_contents($package . '/src/Inside.php', "// package edit\n", FILE_APPEND);
        $gitDiff = static fn(string $directory, string ...$arguments): string
            => (new Process(['git', 'diff', ...$arguments], $directory))->mustRun()->getOutput();
        $provider = new GitDiffProvider();
        $previousDirectory = getcwd();
        self::assertIsString($previousDirectory);

        try {
            self::assertTrue(chdir($package));
            $parsed = $provider->parseStdinPatch($package, $gitDiff($package, '--relative'));
            self::assertSame(['src/Inside.php'], $parsed['files']);
            self::assertSame([4], array_column($parsed['lines']['src/Inside.php'], 'startLine'));
            // Git's default diff of the root file alone names the same path, and must not select the package's file.
            self::assertSame([], $provider->parseStdinPatch($package, $gitDiff($package, '--no-relative', '--', ':/src/Inside.php'))['files']);
            $parsed = $provider->parseStdinPatch($package, $gitDiff($package, '--no-relative'));
            self::assertSame([4], array_column($parsed['lines']['src/Inside.php'], 'startLine'));

            self::assertTrue(chdir($package . '/src'));
            $fromSubfolder = $gitDiff($package . '/src', '--relative');
            self::assertSame(['src/Inside.php'], $provider->parseStdinPatch($package, $fromSubfolder)['files']);
            // With the repository root as the project, the same patch selects the file by its path from that root.
            self::assertSame(['package/src/Inside.php'], $provider->parseStdinPatch($repository, $fromSubfolder)['files']);
            $this->assertRelativeGitDiffMatchesContentPerFile($repository, $package, $gitDiff);
        } finally {
            chdir($previousDirectory);
        }
    }

    /**
     * Assert that a relative patch is matched to the package by the content it records for each file, on disk or staged.
     *
     * @param string $repository - Fixture repository root.
     * @param string $package - Nested package directory inside the repository, which is also the launch directory.
     * @param \Closure(string, string...): string $gitDiff - Runs `git diff` in a directory and returns the patch.
     *
     * @return void - Asserts which files each patch selects for the package. Leaves the package as the launch directory.
     */
    private function assertRelativeGitDiffMatchesContentPerFile(string $repository, string $package, \Closure $gitDiff): void
    {
        self::assertTrue(chdir($package));
        mkdir($package . '/gen');
        mkdir($repository . '/gen');
        $edited = [$repository . '/src/Twin.php', $package . '/src/Twin.php', $package . '/src/Staged.php', $package . '/src/Only.php'];
        $edited[] = $package . '/gen/a.php';
        // Twin.php starts identical in both places and gets the same edit; the root's Staged.php shares only its name.
        foreach ($edited as $file) {
            file_put_contents($file, "<?php\n");
        }
        file_put_contents($repository . '/src/Staged.php', "<?php\n// root\n");
        // The root already holds, under the name the package deletes, the content the package's a.php is about to get.
        file_put_contents($repository . '/gen/b.php', "<?php\n// edit\n");
        file_put_contents($package . '/gen/b.php', "<?php\n// b\n");
        $this->runGit($repository, 'add', '.');
        foreach ($edited as $file) {
            file_put_contents($file, "// edit\n", FILE_APPEND);
        }
        unlink($package . '/gen/b.php');
        $this->runGit($package, 'add', 'src/Staged.php', 'src/Only.php');
        $stagedOnly = $gitDiff($package, '--relative', '--cached', '--', 'src/Only.php');
        file_put_contents($package . '/src/Staged.php', "// later\n", FILE_APPEND);
        file_put_contents($package . '/src/Only.php', "// later\n", FILE_APPEND);
        $provider = new GitDiffProvider();
        $selected = static fn(string $patch): array => $provider->parseStdinPatch($package, $patch)['files'];
        // The deleted b.php records no content and has no surviving destination, so only the package's edited gen/a.php is selected.
        self::assertSame(['gen/a.php'], $selected($gitDiff($package, '--relative', '--', 'gen')));
        // A staged file edited again no longer holds the patch's content on disk, but Git's index does.
        self::assertSame(['src/Staged.php'], $selected($gitDiff($package, '--relative', '--cached', '--', 'src/Staged.php')));
        // Once the index moves on too, no content matches anywhere, and the only directory holding the file decides.
        $this->runGit($package, 'add', 'src/Only.php');
        self::assertSame(['src/Only.php'], $selected($stagedOnly));
        $rename = "diff --git a/src/Old.php b/src/Only.php\nsimilarity index 100%\nrename from src/Old.php\nrename to src/Only.php\n";
        // Only surviving destinations can locate and enter the patch, even when a source name exists elsewhere.
        file_put_contents($repository . '/src/Old.php', "<?php\n// unrelated\n");
        self::assertSame(['src/Only.php'], $selected($rename));
        self::assertSame(['src/Only.php'], $selected("diff --git a/src/Only.php b/src/Only.php\nold mode 100644\nnew mode 100755\n"));
        file_put_contents($repository . '/src/Only.php', "<?php\n// competing destination\n");
        self::assertSame([], $selected($rename));
        // Identical files with identical edits tie, and a tie reads the patch as Git's default: the root file, outside the package.
        self::assertSame([], $selected($gitDiff($package, '--relative', '--', 'src/Twin.php')));
        // Mixed-root tie: 1 matching blob at root vs 1 below package (even with 2 package destinations) still resolves to root.
        $mixedTie = $gitDiff($repository, '--no-relative', '--', 'src/Twin.php')
            . $gitDiff($package, '--relative', '--', 'src/Only.php');
        self::assertSame([], $selected($mixedTie));
        // A -U3 delete-only edit inside the nested package carries context lines and must still match via its new blob ID.
        file_put_contents($package . '/src/Only.php', "<?php\n// line 1\n// line 2\n");
        $this->runGit($package, 'add', 'src/Only.php');
        file_put_contents($package . '/src/Only.php', "<?php\n// line 1\n");
        self::assertSame(['src/Only.php'], $selected($gitDiff($package, '--relative', '-U3', '--', 'src/Only.php')));
        // Git's patch names the new LF blob while the index still holds the old one and the worktree uses CRLF.
        file_put_contents($package . '/.gitattributes', "*.php text eol=crlf\n");
        file_put_contents($package . '/src/Twin.php', "<?php\r\n// package only\r\n");
        // A competing file with conversion disabled keeps its CRLF bytes and cannot identify this LF patch.
        file_put_contents($repository . '/.gitattributes', "*.php -text\n");
        file_put_contents($repository . '/src/Twin.php', "<?php\r\n// package only\r\n");
        $crlfPatch = $gitDiff($package, '--relative', '-U0', '--', 'src/Twin.php');
        $parsed = $provider->parseStdinPatch($package, $crlfPatch);
        self::assertSame(['src/Twin.php'], $parsed['files']);
        self::assertSame([2], array_column($parsed['lines']['src/Twin.php'], 'startLine'));
        // The saved patch must still select the package file after it leaves the index.
        $this->runGit($package, 'rm', '--cached', '-f', 'src/Twin.php');
        self::assertSame(['src/Twin.php'], $selected($crlfPatch));
        // Under text=auto, a bare-CR file (w/-text) at root must not match the LF patch blob.
        file_put_contents($repository . '/.gitattributes', "*.php text=auto\n");
        file_put_contents($repository . '/src/Twin.php', "<?php\r// package only\r");
        self::assertSame(['src/Twin.php'], $provider->parseStdinPatch($package, $crlfPatch)['files']);
        $this->assertStdinPatchHardeningRegressions();
    }

    /**
     * Rejects incomplete file sections, escaping paths and unmapped mnemonic prefixes on stdin.
     * A complete deletion with `+++ /dev/null` leaves no file to scan.
     *
     * @return void - Asserts each invalid patch throws DiffException and deletion-only patches return no files.
     */
    private function assertStdinPatchHardeningRegressions(): void
    {
        $tempDir = $this->tempDir();

        try {
            $provider = new GitDiffProvider();
            $header = "diff --git a/Example.php b/Example.php\n";
            $binary = $header . "GIT binary patch\nliteral 3\nKcmZQzVg>*J3IGNG\n";
            self::assertSame(['Example.php'], $provider->parseStdinPatch($tempDir, $binary . "\n")['files']);
            $invalidPatches = [
                $header . "new mode 100755\n",
                $header . "rename to Example.php\n",
                $header . "copy from other.php\nrename to Example.php\n",
                "--- Example.php\n+++ Example.php\n@@ -0 +1 @@\n-a\n+b\n",
                "--- Example.php\n+++ Example.php\n@@ -1 +0 @@\n-a\n+b\n",
                $header . "GIT binary patch\n",
                $binary,
                $binary . "\ndelta 3\n",
                $header . "GIT binary patch\nliteral 3\nKcmZQzVg>*J\n\n",
                $binary . "\ndelta 3\nKcmZQzVg>*J3IGNG\n\ndelta 3\nKcmZQzVg>*J3IGNG\n\n",
                "GIT binary patch\nliteral 3\nKcmZQzVg>*J3IGNG\n\n",
                $header . "Binary files a/Example.php\n",
                $header . "old mode 100644\nnew mode invalid\n",
                $header . "new file mode 100649\n",
                $header . "new file mode 100644\n",
                $header . "deleted file mode 100644\n",
                $header . "new file mode 100644\nindex e69de29..0000000\n",
                $header . "deleted file mode 100644\nindex 1234567..1234567\n",
                $header . "new file mode 100644\nindex 0000000..e69\n",
                $header . "deleted file mode 100644\nindex 473a0f4..0",
                $header . "new file mode 100644\nindex 1234567..1234567\nindex 0000000..e69de29\n",
                $header . "new file mode 100644\ndeleted file mode 100644\nindex 0000000..e69de29\n",
                "diff --git a/only.php\nnew file mode 100644\nindex 0000000..e69de29\n",
                "--- Example.php\n+++ Example.php\n@@ -1 +1 @@\n-a\n+b\nrename to other.php\n",
                "diff --git a/New.php b/New.php\nnew file mode 100644\nindex 0000000..1234567\n",
                "diff --git a/Old.php b/Old.php\ndeleted file mode 100644\nindex 1234567..0000000\n",
                "diff --git a/old.php b/new.php\nsimilarity index 81%\nrename from old.php\nrename to new.php\nindex 1111111..2222222 100644\n",
                "diff --git a/old.php b/new.php\nsimilarity index 74%\nrename from old.php\nrename to new.php\n",
                "diff --git a/../outside.php b/../outside.php\n--- a/../outside.php\n+++ b/../outside.php\n@@ -1 +1 @@\n-a\n+b\n",
                "diff --git a/my file.php b/../escape.php\n--- a/my file.php\n+++ b/../escape.php\n@@ -1 +1 @@\n-a\n+b\n",
                "--- /etc/passwd\n+++ /etc/passwd\n@@ -1 +1 @@\n-a\n+b\n",
                "diff --git i/new.php c/new.php\ndeleted file mode 100644\n--- i/new.php\n+++ /dev/null\n@@ -1 +0,0 @@\n-a\n",
                "diff --git b/my new.php a/my old.php\nsimilarity index 100%\nrename from my new.php\nrename to my old.php\n",
            ];
            foreach ([['i', 'w'], ['b', 'a'], ['w', 'i'], ['w', 'c'], ['w', 'o'], ['i', 'c'], ['2', '1']] as [$old, $new]) {
                $invalidPatches[] = "diff --git $old/app.php $new/app.php\n--- $old/app.php\n+++ $new/app.php\n@@ -1 +1 @@\n-a\n+b\n";
            }
            foreach ($invalidPatches as $patch) {
                $threw = false;
                try {
                    $provider->parseStdinPatch($tempDir, $patch);
                } catch (DiffException) {
                    $threw = true;
                }
                self::assertTrue($threw, 'Expected DiffException for invalid stdin patch: ' . $patch);
            }

            // The second ` b/` belongs to the destination name. Splitting there would mistake the last component for a drive path.
            $rename = "diff --git a/Old.php b/docs b/C:note.php\nsimilarity index 100%\nrename from Old.php\nrename to docs b/C:note.php\n";
            self::assertSame(['docs b/C:note.php'], $provider->parseStdinPatch($tempDir, $rename)['files']);

            // Real folders can share Git's reversed prefix letters. The move metadata names both in full.
            $move = "diff --git b/my old.php a/my new.php\nsimilarity index 100%\nrename from b/my old.php\nrename to a/my new.php\n";
            self::assertSame(['a/my new.php'], $provider->parseStdinPatch($tempDir, $move)['files']);

            // Valid space-bearing filenames containing a standalone dot segment remain accepted.
            $spacedDotPatch = "diff --git a/my . file.php b/my . file.php\n--- a/my . file.php\n+++ b/my . file.php\n@@ -1 +1 @@\n-<?php\n+<?php\n";
            self::assertSame(['my . file.php'], $provider->parseStdinPatch($tempDir, $spacedDotPatch)['files']);

            file_put_contents($tempDir . '/Existing.php', "<?php\n");
            $deletionPatch = "diff --git a/Existing.php b/Existing.php\ndeleted file mode 100644\n--- a/Existing.php\n+++ /dev/null\n@@ -1 +0,0 @@\n-<?php\n";
            self::assertSame([], $provider->parseStdinPatch($tempDir, $deletionPatch)['files']);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Remove a temporary directory tree.
     *
     * @param string $path - Temporary directory to delete; a non-directory path is left untouched.
     *
     * @return void - Removes the tree recursively, unlinking child symlinks without following them.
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

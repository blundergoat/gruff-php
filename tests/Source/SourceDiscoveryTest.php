<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Source;

use GruffPhp\Engine\Source\SourceDiscovery;
use GruffPhp\Engine\Source\SourceFile;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Covers deterministic non-Git scanning and Git-aware visibility.
 * Checks ignore overrides, lockfile eligibility, glob patterns, and missing-path reporting.
 * Checks canonical deduplication of equivalent absolute and relative requests.
 */
final class SourceDiscoveryTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    /**
     * Remove temporary discovery projects created by tests.
     *
     * @return void - Cleans up project directories registered by tempDir().
     */
    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $tempDir) {
            $this->removeDir($tempDir);
        }
    }

    /**
     * A warm scan must describe the same inputs as the first scan, including when Git lists the cache files individually.
     *
     * @param bool $withGit - Initialise a worktree to exercise Git discovery instead of the filesystem walk.
     *
     * @return void - Checks complete JSON, explicit cache operands and the visibility of unrelated files in the cache directory.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testResultCacheDoesNotChangeWholeProjectReports(bool $withGit): void
    {
        $root = $this->tempDir();
        if ($withGit) {
            $this->requireGit();
            $this->runGit($root, ['init', '-q']);
        }

        $this->writeFile($root, 'app.php', "<?php\nfunction ok(): int { return 1; }\n");
        // Checking the cache on a repeat scan must also work on hosts that disable scandir.
        $command = [
            PHP_BINARY, '-d', 'disable_functions=scandir', dirname(__DIR__, 2) . '/bin/gruff-php',
            'analyse', '--no-config', '--no-baseline', '--fail-on=none', '--format=json', '.',
        ];
        $cold    = (new Process($command, $root))->mustRun()->getOutput();
        $entries = glob($root . '/.gruff-cache/*.json');
        self::assertIsArray($entries);
        self::assertCount(1, $entries);
        foreach ([2, 3] as $scanNumber) {
            self::assertSame($cold, (new Process($command, $root))->mustRun()->getOutput(), 'JSON changed on scan ' . $scanNumber);
        }
        if ($withGit) {
            $status = (new Process(['git', 'status', '--porcelain'], $root))->mustRun()->getOutput();
            self::assertSame("?? app.php\n", $status, 'A scan must not add its cache to the user\'s Git status.');
        }

        $discovery = new SourceDiscovery($root);
        $cachePath = '.gruff-cache/' . basename($entries[0]);
        self::assertSame(['.gruff-cache'], $discovery->discover(['.gruff-cache'])->ignoredPaths);
        self::assertSame($cachePath, $discovery->discover([$cachePath])->files[0]->displayPath);
        // The cache's own ignore file must not hide its entries from someone who asks to inspect them.
        self::assertSame(
            ['.gruff-cache/.gitignore', $cachePath],
            array_map(static fn (SourceFile $file): string => $file->displayPath, $discovery->discover(['.gruff-cache'], true)->files),
        );
        // Git already hides the folder, so a configured ignore has nothing left to report. A directory walk still credits the config.
        self::assertSame(
            $withGit ? [] : ['config'],
            array_column($discovery->discover([], false, ['.gruff-cache'])->ignoredPathDetails, 'source'),
        );

        if (!$withGit) {
            // Only regular files count as internal cache entries, even when a directory has a matching name.
            self::assertTrue(mkdir($root . '/.gruff-cache/' . str_repeat('a', 64) . '.json'));
            self::assertSame(['.gruff-cache'], $discovery->discover([])->ignoredPaths);
        }

        // A directory walk reports the whole excluded tree. Git skips what the cache's ignore file covers and names files in other folders.
        $this->writeFile($root, '.gruff-cache/manual.php', "<?php\n");
        $this->writeFile($root, 'lib/' . $cachePath, '{}');
        self::assertSame(
            $withGit ? ['lib/' . $cachePath] : ['.gruff-cache', 'lib/.gruff-cache'],
            $discovery->discover([])->ignoredPaths,
        );
    }

    /**
     * Verify non-Git discovery sorts PHP paths and excludes vendor and build directories.
     *
     * @return void - Asserts the exact discovered paths, vendor and build exclusions, and no missing inputs.
     */
    public function testNonGitDiscoveryDiscoversPhpFilesDeterministicallyAndIgnoresDefaultDirectories(): void
    {
        $root = $this->tempDir();
        $this->writeFile($root, 'alpha.php', "<?php\n");
        $this->writeFile($root, 'nested/beta.php', "<?php\n");
        $this->writeFile($root, 'vendor/ignored.php', "<?php\n");
        $this->writeFile($root, 'cache/ignored.php', "<?php\n");
        $this->writeFile($root, 'build/ignored.php', "<?php\n");
        $this->writeFile($root, 'generated/ignored.php', "<?php\n");

        $result = (new SourceDiscovery($root))->discover(['.']);

        self::assertSame([
                             'alpha.php',
                             'cache/ignored.php',
                             'generated/ignored.php',
                             'nested/beta.php',
                         ], array_map(static fn($file): string => $file->displayPath, $result->files));

        self::assertContains('vendor', $result->ignoredPaths);
        self::assertContains('build', $result->ignoredPaths);
        self::assertSame([], $result->missingPaths);
    }

    /**
     * Verify a walked minified file is listed only when gruff-php would scan it.
     * Vendored code is skipped as one directory even under a .gitignore (FAMILY-CONTRACT.md section 7).
     *
     * @return void - Asserts discovered files and ignored paths for the minified and vendor fixtures.
     */
    public function testWalkListsEligibleMinifiedFilesAndSkipsVendorUnderAGitignore(): void
    {
        $root = $this->tempDir();
        $this->writeFile($root, '.gitignore', "*.log\n");
        $this->writeFile($root, 'alpha.php', "<?php\n");
        $this->writeFile($root, 'Vendor/acme/Copied.php', "<?php\n");
        $this->writeFile($root, 'config/settings.min.json', "{}\n");
        $this->writeFile($root, 'public/jquery.min.js', "var a=1;\n");

        $result = (new SourceDiscovery($root))->discover(['.']);

        // gruff-php scans .gitignore as text, so it is listed beside the one PHP file.
        self::assertSame(['.gitignore', 'alpha.php'], array_map(static fn($file): string => $file->displayPath, $result->files));
        // gruff-php never scans .js, so the minified script is unsupported rather than listed as ignored.
        self::assertSame(['Vendor', 'config/settings.min.json'], $result->ignoredPaths);
    }

    /**
     * Verify Git worktree discovery follows Git visibility and nested ignore files.
     *
     * @return void - Asserts tracked and untracked visible paths, nested exclusions, and no missing inputs.
     */
    public function testGitWorkTreeDiscoveryUsesGitVisibleFilesAndNestedIgnores(): void
    {
        $this->requireGit();

        $root = $this->tempDir();
        $this->runGit($root, ['init', '-q']);
        $this->writeFile($root, '.gitignore', "*.local.json\n.goat-flow/dashboard-state.json\n");
        $this->writeFile($root, '.agents/skills/goat/SKILL.md', "# Skill\n");
        $this->writeFile($root, '.claude/hooks/deny-dangerous.sh', "#!/usr/bin/env bash\n");
        $this->writeFile($root, '.claude/settings.json', "{}\n");
        $this->writeFile($root, '.claude/settings.local.json', "{}\n");
        $this->writeFile($root, '.codex/config.toml', "model = \"gpt\"\n");
        $this->writeFile($root, '.github/workflows/ci.yml', "name: ci\n");
        $this->writeFile($root, '.goat-flow/dashboard-state.json', "{}\n");
        $this->writeFile($root, '.goat-flow/tasks/.gitignore', "*\n!.gitignore\n!README.md\n");
        $this->writeFile($root, '.goat-flow/tasks/README.md', "# Tasks\n");
        $this->writeFile($root, '.goat-flow/tasks/local-task.md', "# Local task\n");
        $this->writeFile($root, 'src/Tracked.php', "<?php\n");
        $this->writeFile($root, 'src/Untracked.php', "<?php\n");
        $this->runGit($root, [
            'add',
            '.gitignore',
            '.agents/skills/goat/SKILL.md',
            '.claude/hooks/deny-dangerous.sh',
            '.claude/settings.json',
            '.codex/config.toml',
            '.github/workflows/ci.yml',
            '.goat-flow/tasks/.gitignore',
            '.goat-flow/tasks/README.md',
            'src/Tracked.php',
        ]);

        $result = (new SourceDiscovery($root))->discover(['.']);
        $paths  = array_map(static fn($file): string => $file->displayPath, $result->files);

        self::assertSame([
                             '.agents/skills/goat/SKILL.md',
                             '.claude/hooks/deny-dangerous.sh',
                             '.claude/settings.json',
                             '.codex/config.toml',
                             '.github/workflows/ci.yml',
                             '.gitignore',
                             '.goat-flow/tasks/.gitignore',
                             '.goat-flow/tasks/README.md',
                             'src/Tracked.php',
                             'src/Untracked.php',
                         ], $paths);
        self::assertNotContains('.claude/settings.local.json', $paths);
        self::assertNotContains('.goat-flow/dashboard-state.json', $paths);
        self::assertNotContains('.goat-flow/tasks/local-task.md', $paths);
        self::assertSame([], $result->missingPaths);
    }

    /**
     * Verify an explicit supported file bypasses Git ignore rules.
     *
     * @return void - Asserts the ignored file is discovered with either flag setting and the default ignore list is empty.
     */
    public function testExplicitSupportedFileBypassesGitIgnoreRules(): void
    {
        $this->requireGit();

        $root = $this->tempDir();
        $this->runGit($root, ['init', '-q']);
        $this->writeFile($root, '.gitignore', "*.local.json\n");
        $this->writeFile($root, 'visible.php', "<?php\n");
        $this->writeFile($root, 'secret.local.json', "{}\n");

        $default = (new SourceDiscovery($root))->discover(['secret.local.json']);
        self::assertSame(['secret.local.json'], array_map(static fn($file): string => $file->displayPath, $default->files));
        self::assertSame([], $default->ignoredPaths);

        $included = (new SourceDiscovery($root))->discover(['secret.local.json'], shouldIncludeIgnored: true);
        self::assertSame(['secret.local.json'], array_map(static fn($file): string => $file->displayPath, $included->files));
    }

    /**
     * Verify ignored directories can be included explicitly.
     *
     * @return void - Asserts that the include-ignored result contains the vendor and build fixture files.
     */
    public function testCanIncludeIgnoredDirectoriesExplicitly(): void
    {
        $root   = $this->fixtureRoot('mixed');
        $result = (new SourceDiscovery($root))->discover(['.'], shouldIncludeIgnored: true);

        self::assertSame([
                             'alpha.php',
                             'build/ignored.php',
                             'cache/ignored.php',
                             'generated/ignored.php',
                             'nested/beta.php',
                             'package-lock.json',
                             'vendor/ignored.php',
                         ], array_map(static fn($file): string => $file->displayPath, $result->files));
    }

    /**
     * Verify lockfile names do not override ordinary extension eligibility.
     *
     * @return void - Asserts package-lock.json is discovered and composer.lock is omitted.
     */
    public function testLockfilesFollowOrdinaryExtensionEligibility(): void
    {
        $root   = $this->fixtureRoot('mixed');
        $result = (new SourceDiscovery($root))->discover(['.']);

        $paths = array_map(static fn($file): string => $file->displayPath, $result->files);
        self::assertContains('package-lock.json', $paths, 'Eligible JSON lockfiles must be scanned.');
        self::assertNotContains('composer.lock', $paths, 'Unsupported .lock files remain extension-ineligible.');
    }

    /**
     * Verify an explicit eligible lockfile is scanned without an include flag.
     *
     * @return void - Asserts package-lock.json is the sole discovered file and no ignored paths are reported.
     */
    public function testExplicitEligibleLockfileIsScannedWithoutIncludeFlag(): void
    {
        $root   = $this->fixtureRoot('mixed');
        $result = (new SourceDiscovery($root))->discover(['package-lock.json']);

        self::assertSame(['package-lock.json'], array_map(static fn($file): string => $file->displayPath, $result->files));
        self::assertSame([], $result->ignoredPaths);
    }

    /**
     * Verify configured ignores use project relative glob patterns.
     *
     * @return void - Asserts configured exclusions still apply when built-in ignores are bypassed.
     */
    public function testConfiguredIgnoresUseProjectRelativeGlobPatterns(): void
    {
        $root   = $this->fixtureRoot('mixed');
        $result = (new SourceDiscovery($root))->discover(
                                      ['.'],
            shouldIncludeIgnored:     true,
            configuredIgnorePatterns: ['nested/**', 'build'],
        );

        self::assertSame([
                             'alpha.php',
                             'cache/ignored.php',
                             'generated/ignored.php',
                             'package-lock.json',
                             'vendor/ignored.php',
                         ], array_map(static fn($file): string => $file->displayPath, $result->files));
        self::assertContains('nested', $result->ignoredPaths);
        self::assertContains('build', $result->ignoredPaths);
    }

    /**
     * Verify missing paths are reported.
     *
     * @return void - Asserts the missing operand is reported and makes hasInputErrors() true.
     */
    public function testReportsMissingPaths(): void
    {
        $root   = $this->fixtureRoot('mixed');
        $result = (new SourceDiscovery($root))->discover(['missing.php']);

        self::assertSame(['missing.php'], $result->missingPaths);
        self::assertTrue($result->hasInputErrors());
    }

    /**
     * Verify source discovery classifies supported PHP and text files while skipping unsupported files.
     *
     * @return void - Asserts file types, isPhp() results, and no input errors when an empty operand selects the root.
     */
    public function testClassifiesSupportedSourceTypesAndSkipsUnsupportedFiles(): void
    {
        $root = $this->tempDir();
        file_put_contents($root . '/.editorconfig', "root = true\n");
        file_put_contents($root . '/.gitignore', "vendor/\n");
        file_put_contents($root . '/README.md', "# Fixture\n");
        self::assertTrue(mkdir($root . '/bin'));
        file_put_contents($root . '/bin/hook.sh', "#!/usr/bin/env bash\n");
        file_put_contents($root . '/config.toml', "name = \"fixture\"\n");
        file_put_contents($root . '/index.php', "<?php\n");
        file_put_contents($root . '/settings.yaml', "rules: {}\n");
        file_put_contents($root . '/.env.local', "APP_ENV=test\n");
        file_put_contents($root . '/notes.txt', "plain text\n");

        $result = (new SourceDiscovery($root))->discover(['']);
        $files  = array_map(
            static fn($file): array => [$file->displayPath, $file->type, $file->isPhp()],
            $result->files,
        );

        self::assertSame([
                             ['.editorconfig', 'text', false],
                             ['.env.local', 'text', false],
                             ['.gitignore', 'text', false],
                             ['README.md', 'text', false],
                             ['bin/hook.sh', 'text', false],
                             ['config.toml', 'text', false],
                             ['index.php', 'php', true],
                             ['settings.yaml', 'text', false],
                         ], $files);
        self::assertSame([], $result->missingPaths);
        self::assertSame([], $result->ignoredPaths);
        self::assertFalse($result->hasInputErrors());
    }

    /**
     * Verify duplicate absolute and relative requests collapse to canonical files.
     *
     * @return void - Asserts three equivalent requests produce one displayed file path.
     */
    public function testCanonicalisesDuplicateAbsoluteAndRelativeRequests(): void
    {
        $root = $this->tempDir();
        file_put_contents($root . '/alpha.php', "<?php\n");

        $result = (new SourceDiscovery($root))->discover(['alpha.php', $root . '/alpha.php', './alpha.php']);

        self::assertSame(['alpha.php'], array_map(static fn($file): string => $file->displayPath, $result->files));
    }

    /**
     * Verify control metadata stays scannable while configured question-mark globs remain authoritative.
     *
     * @return void - Asserts the metadata file is discovered and src/A.php and src/B.php are ignored by src/?.php.
     */
    public function testControlMetadataAndConfiguredIgnorePatternsAtNestedPaths(): void
    {
        $root = $this->tempDir();
        self::assertTrue(mkdir($root . '/src', 0777, true));
        self::assertTrue(mkdir($root . '/.goat-flow/logs', 0777, true));
        file_put_contents($root . '/src/A.php', "<?php\n");
        file_put_contents($root . '/src/B.php', "<?php\n");
        file_put_contents($root . '/.goat-flow/logs/ignored.php', "<?php\n");

        $result = (new SourceDiscovery($root))->discover(['.'], configuredIgnorePatterns: ['src/?.php']);

        self::assertSame(['.goat-flow/logs/ignored.php'], array_map(static fn($file): string => $file->displayPath, $result->files));
        self::assertContains('src/A.php', $result->ignoredPaths);
        self::assertContains('src/B.php', $result->ignoredPaths);
    }

    /**
     * Verify ignored path details carry the source category and matching pattern.
     *
     * @return void - Asserts configured and default exclusions retain their source categories and matching patterns.
     */
    public function testIgnoredPathDetailsCarrySourceAndPattern(): void
    {
        $root = $this->tempDir();
        $this->writeFile($root, 'src/A.php', "<?php\n");
        $this->writeFile($root, 'legacy/B.php', "<?php\n");
        $this->writeFile($root, 'vendor/c.php', "<?php\n");

        $result  = (new SourceDiscovery($root))->discover(['.'], configuredIgnorePatterns: ['legacy/**']);
        $details = array_map(
            static fn($ignoredPath): array => [$ignoredPath->path, $ignoredPath->source, $ignoredPath->pattern],
            $result->ignoredPathDetails,
        );

        self::assertContains(['legacy', 'config', 'legacy/**'], $details);
        self::assertContains(['vendor', 'default', 'vendor'], $details);
    }

    /**
     * Verify diff discovery skips changed non-source symlinks and preserves POSIX backslash operands verbatim.
     *
     * @return void - Asserts a changed Markdown symlink succeeds while a missing backslash operand stays missing.
     */
    public function testDiffDiscoverySkipsNonSourceSymlinksAndPreservesPosixBackslashOperand(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX symlink and backslash semantics only.');
        }

        $root = $this->tempDir();
        $this->writeFile($root, 'AGENTS.md', "# Guide\n");
        $this->writeFile($root, 'assets/logo.bin', "bin\n");
        $this->writeFile($root, 'src/a.php', "<?php\n");
        self::assertTrue(symlink($root . '/AGENTS.md', $root . '/CLAUDE.md'));
        self::assertTrue(symlink($root . '/assets/logo.bin', $root . '/logo-link.bin'));

        $diffDiscovery = (new SourceDiscovery($root, ['CLAUDE.md', 'logo-link.bin', 'src/a.php']))
            ->discover(['.'], configuredIgnorePatterns: ['CLAUDE.md']);
        self::assertFalse($diffDiscovery->hasInputErrors());
        self::assertSame(['src/a.php'], array_map(static fn($file): string => $file->displayPath, $diffDiscovery->files));

        $backslashDiscovery = (new SourceDiscovery($root))->discover(['src\\a.php']);
        self::assertSame([], $backslashDiscovery->files);
        self::assertSame(['src\\a.php'], $backslashDiscovery->missingPaths);
    }

    /**
     * Verify a walked diff scan names a changed source link once and still reads the other changed file.
     *
     * @return void - Asserts the link is reported whether discovery finds it in a directory or receives it by name.
     */
    public function testDiffDiscoveryNamesASkippedSourceSymlink(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX symlink semantics only.');
        }

        $root = $this->tempDir();
        $this->writeFile($root, 'src/target.php', "<?php\n");
        $this->writeFile($root, 'src/edited.php', "<?php\n");
        self::assertTrue(symlink($root . '/src/target.php', $root . '/src/link.php'));
        $discovery = new SourceDiscovery($root, ['src/edited.php', 'src/link.php']);

        $result = $discovery->discover(['.', 'src/link.php']);

        self::assertFalse($result->hasInputErrors());
        self::assertSame(['src/edited.php'], array_map(static fn($file): string => $file->displayPath, $result->files));
        self::assertSame(['src/link.php'], $result->skippedLinks);
        self::assertSame([], (new SourceDiscovery($root))->discover(['.'])->skippedLinks);
    }

    /**
     * A link must not hide that its target has a literal backslash, or the scan would read or skip the wrong file.
     *
     * @param string $operand - Link to the file, link to its folder, or the file below the linked folder.
     * @param bool   $shouldIncludeIgnored - Exercise directory walking when true and the Git listing otherwise.
     *
     * @return void - Asserts that naming the link refuses the scan, as naming the file itself does.
     */
    #[TestWith(['link.php', false])]
    #[TestWith(['link.php', true])]
    #[TestWith(['folder', false])]
    #[TestWith(['folder', true])]
    #[TestWith(['folder/run.php', false])]
    public function testLinksToBackslashNamesRefuseTheScan(string $operand, bool $shouldIncludeIgnored): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX symlink semantics only.');
        }

        $root = $this->tempDir();
        $this->writeFile($root, 'a\\b/run.php', "<?php\n");
        $this->writeFile($root, 'a/b/run.php', "<?php\n");
        self::assertTrue(symlink($root . '/a\\b/run.php', $root . '/link.php'));
        self::assertTrue(symlink($root . '/a\\b', $root . '/folder'));
        (new Process(['git', 'init', '-q'], $root))->mustRun();

        $result = (new SourceDiscovery($root, ['a\\b/run.php', 'link.php', 'folder']))->discover([$operand], $shouldIncludeIgnored);
        self::assertStringContainsString('literal backslash', (string) $result->pathError);
    }

    /**
     * Naming a link asks about the file it points to, whichever way discovery lists files.
     *
     * @param bool $useGit - Exercise the Git listing when true and directory walking otherwise.
     *
     * @return void - Asserts a changed target is checked, even if the link did not change, and an excluded link is skipped without a note.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testNamedSymlinkStandsForItsChangedTarget(bool $useGit): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX symlink semantics only.');
        }

        $root = $this->tempDir();
        $this->writeFile($root, 'target.php', "<?php\n");
        self::assertTrue(symlink($root . '/target.php', $root . '/link.php'));
        if ($useGit) {
            (new Process(['git', 'init', '-q'], $root))->mustRun();
        }

        foreach ([['link.php', 'target.php'], ['target.php']] as $changed) {
            $result = (new SourceDiscovery($root, $changed))->discover(['link.php']);
            self::assertSame(['target.php'], array_map(static fn($file): string => $file->displayPath, $result->files));
            self::assertSame([], $result->skippedLinks);
        }

        self::assertTrue(symlink($root . '/target.php', $root . '/link.md'));
        $otherType = (new SourceDiscovery($root, ['target.php']))->discover(['target.php', 'link.md']);
        self::assertSame(['php'], array_map(static fn($file): string => $file->type, $otherType->files));

        $linkOnly = new SourceDiscovery($root, ['link.php']);
        self::assertSame(['link.php'], $linkOnly->discover(['link.php'])->skippedLinks);
        $excluded = $linkOnly->discover(['link.php'], configuredIgnorePatterns: ['link.php']);
        self::assertSame([[], []], [$excluded->files, $excluded->skippedLinks]);
    }

    /**
     * One link out of the project must not stop the scan of everything else, whichever way discovery lists files.
     *
     * @param bool $useGit - Exercise the Git listing when true and directory walking otherwise.
     *
     * @return void - Asserts the link is named, unless it is excluded, and the other file is checked.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLinksOutsideTheProjectAreSkippedByName(bool $useGit): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX symlink semantics only.');
        }

        // Built-in exclusions include build/, but a folder above the project must not hide the link.
        $outside = $this->tempDir();
        $parent  = $outside . '/build';
        $this->writeFile($parent, 'README.md', "# Outer\n");
        $this->writeFile($outside, 'shared/old.php', "<?php\n");
        $this->writeFile($parent, 'package/run.php', "<?php\n");
        $root = $parent . '/package';
        self::assertTrue(symlink('../README.md', $root . '/README.md'));
        if ($useGit) {
            // Git keeps listing docs/old.php after a link replaces the folder.
            $this->writeFile($root, 'docs/old.php', "<?php\n");
            (new Process(['git', 'init', '-q'], $root))->mustRun();
            (new Process(['git', 'add', 'docs'], $root))->mustRun();
            self::assertTrue(unlink($root . '/docs/old.php') && rmdir($root . '/docs'));
        }
        self::assertTrue(symlink('../../shared', $root . '/docs'));

        // A changed-only branch comparison passes each changed file by name.
        foreach ([['.'], ['run.php', 'README.md']] as $operands) {
            $result = (new SourceDiscovery($root))->discover($operands);
            self::assertNull($result->pathError);
            self::assertSame(['run.php'], array_map(static fn($file): string => $file->displayPath, $result->files));
            self::assertSame(['README.md'], $result->skippedLinks);

            $excluded = (new SourceDiscovery($root))->discover($operands, configuredIgnorePatterns: ['*.md']);
            self::assertSame([null, []], [$excluded->pathError, $excluded->skippedLinks]);
            // An exclusion names a path in the project, so one that matches only the outside file has no effect.
            $unrelated = (new SourceDiscovery($root))->discover($operands, configuredIgnorePatterns: ['**/build/README.md']);
            self::assertSame([null, ['README.md']], [$unrelated->pathError, $unrelated->skippedLinks]);
        }
    }

    /**
     * Resolve a source-discovery fixture root.
     *
     * @param string $name - Subdirectory name resolved under tests/Fixtures/Source.
     *
     * @return string - canonical absolute path to the fixture root with symlinks resolved
     */
    private function fixtureRoot(string $name): string
    {
        $root = realpath(__DIR__ . '/../Fixtures/Source/' . $name);

        self::assertIsString($root);

        return $root;
    }

    /**
     * Create a temporary source-discovery project.
     *
     * @return string - absolute path to the freshly created project root, registered for teardown
     */
    private function tempDir(): string
    {
        $path = sys_get_temp_dir() . '/gruff-source-discovery-' . bin2hex(random_bytes(6));

        self::assertTrue(mkdir($path));
        $this->tempDirs[] = $path;

        return $path;
    }

    /**
     * Require the git executable for Git worktree discovery tests.
     *
     * @return void - Skips the current test when git --version fails.
     */
    private function requireGit(): void
    {
        $process = new Process(['git', '--version']);
        $process->run();

        if (!$process->isSuccessful()) {
            self::markTestSkipped('git is not available.');
        }
    }

    /**
     * Run a git command inside a temporary fixture project.
     *
     * @param string       $root - Working directory for the Git command.
     * @param list<string> $args - Arguments passed after the git executable name.
     *
     * @return void - Asserts that the Git command exits with status zero.
     */
    private function runGit(string $root, array $args): void
    {
        $process = new Process(array_merge(['git'], $args), $root);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    /**
     * Write a fixture file, creating parent directories as needed.
     *
     * @param string $root - Base directory for the project-relative file path.
     * @param string $path - Project-relative file path.
     * @param string $contents - Bytes written to the fixture file.
     *
     * @return void - Creates missing parent directories and writes the fixture contents.
     */
    private function writeFile(string $root, string $path, string $contents): void
    {
        $absolutePath = $root . '/' . $path;
        $directory    = dirname($absolutePath);

        if (!is_dir($directory)) {
            self::assertTrue(mkdir($directory, 0777, true));
        }

        file_put_contents($absolutePath, $contents);
    }

    /**
     * Remove a temporary directory tree.
     *
     * @param string $path - Directory tree to remove; non-directory paths are left untouched.
     *
     * @return void - Deletes the directory tree when it exists; child directory symlinks are unlinked.
     */
    private function removeDir(string $path): void
    {
        if (!is_dir($path)) {

            return;
        }

        $items = scandir($path);
        self::assertIsArray($items);

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $child = $path . '/' . $item;
            is_dir($child) && !is_link($child) ? $this->removeDir($child) : unlink($child);
        }

        rmdir($path);
    }
}

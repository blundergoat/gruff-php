<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use GruffPhp\Results\Diff\GitDiffProvider;
use JsonException;
use Symfony\Component\Process\Process;

/**
 * Checks how --fail-on-new compares findings with a baseline or Git ref and handles a missing reference.
 * Also checks which method size changes the hook reports against a Git base.
 */
final class NewFindingsGateCliTest extends CliTestCase
{
    /**
     * Project root of the throwaway new-findings fixture created per test.
     */
    private string $project = '';

    /**
     * Create a temporary project with a README and a Calc fixture containing documented alpha.
     *
     * @return void - Creates and populates the per-test project directory.
     */
    protected function setUp(): void
    {
        $this->project = $this->tempDir();
        $this->writeProjectFile('README.md', "New-findings gate fixture.\n");
        $this->writeCalc(false);
    }

    /**
     * Remove the temporary fixture.
     *
     * @return void - Removes the fixture directory and its contents when it exists.
     */
    protected function tearDown(): void
    {
        $this->removeDir($this->project);
    }

    /**
     * Verify --fail-on-new passes (exit 0, zero new) when every finding is baselined.
     *
     * @throws JsonException - If the CLI output cannot be decoded as JSON.
     *
     * @return void - Asserts exit 0, zero new findings and no failure reason.
     */
    public function testPassesWhenNoNewFindings(): void
    {
        $this->runGruff(['analyse', 'src', '--no-config', '--fail-on', 'none', '--generate-baseline', 'gruff-baseline.json']);

        $process = $this->runGruff(['analyse', 'src', '--no-config', '--baseline', 'gruff-baseline.json', '--fail-on-new', '--format', 'json']);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $report = $this->decodeJsonOutput($process);
        self::assertSame(0, $this->newFindingsCount($report));
        self::assertNull($this->failureReason($report));
    }

    /**
     * Verify --fail-on-new passes when the comparison with HEAD has no changes.
     *
     * @throws JsonException - If the CLI output cannot be decoded as JSON.
     *
     * @return void - Asserts exit 0, zero new findings and no failure reason against unchanged HEAD.
     */
    public function testFailOnNewDoesNotApplyDefaultTotalGate(): void
    {
        $this->writeCalc(true);
        $this->recordBase();

        $process = $this->runGruff(['analyse', 'src', '--no-config', '--no-baseline', '--diff-vs', 'HEAD', '--fail-on-new', '--format', 'json']);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $report = $this->decodeJsonOutput($process);
        self::assertSame(0, $this->newFindingsCount($report));
        self::assertNull($this->failureReason($report));
    }

    /**
     * Verify explicit --fail-on none bypasses a configured new-findings gate without a reference.
     *
     * @return void - Asserts exit 0 and absence of the missing-reference diagnostic.
     */
    public function testExplicitFailOnOverridesConfiguredNewFindingsGate(): void
    {
        $this->writeProjectFile(
            'gate.yaml',
            "schemaVersion: gruff-php.config.v0.1\nfailureConditions:\n    newFindings:\n        severityThresholds:\n            error: 0\n",
        );

        $process = $this->runGruff(['analyse', 'src', '--config', 'gate.yaml', '--no-baseline', '--fail-on', 'none', '--format', 'text']);

        self::assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        self::assertStringNotContainsString('new-findings gate needs a reference point', $process->getOutput());
    }

    /**
     * Verify --fail-on-new fails with a "new" scope on a finding not in the baseline.
     *
     * @throws JsonException - If the CLI output cannot be decoded as JSON.
     *
     * @return void - Asserts exit 1 with failure scope new and threshold kind error.
     */
    public function testFailsOnBaselineNewFinding(): void
    {
        $this->runGruff(['analyse', 'src', '--no-config', '--fail-on', 'none', '--generate-baseline', 'gruff-baseline.json']);
        $this->writeCalc(true);

        $process = $this->runGruff(['analyse', 'src', '--no-config', '--baseline', 'gruff-baseline.json', '--fail-on-new', '--format', 'json']);

        self::assertSame(1, $process->getExitCode());
        $failureReason = $this->failureReason($this->decodeJsonOutput($process));
        self::assertIsArray($failureReason);
        self::assertSame('new', $failureReason['scope'] ?? null);
        self::assertSame('error', $failureReason['thresholdKind'] ?? null);
    }

    /**
     * Verify --fail-on-new fails on a finding introduced versus a --diff-vs base ref.
     *
     * @throws JsonException - If the CLI output cannot be decoded as JSON.
     *
     * @return void - Asserts exit 1 and failure scope new after adding a TODO-crowded method.
     */
    public function testFailsOnDiffVsIntroducedFinding(): void
    {
        $this->recordBase();
        $this->writeCalc(true);

        $process = $this->runGruff(['analyse', 'src', '--no-config', '--no-baseline', '--diff-vs', 'HEAD', '--fail-on-new', '--format', 'json']);

        self::assertSame(1, $process->getExitCode());
        $failureReason = $this->failureReason($this->decodeJsonOutput($process));
        self::assertIsArray($failureReason);
        self::assertSame('new', $failureReason['scope'] ?? null);
    }

    /**
     * All three methods grow. One stays below the threshold and one starts at it, so only the middle method crosses it.
     *
     * @return void - Only the method growing from 149 to 150 lines enters the upper band.
     * @throws JsonException - If the hook fails to return a machine report.
     */
    public function testHookReportsOnlyTheMethodCrossingTheUpperBoundary(): void
    {
        // The declaration and closing brace account for two lines of each method.
        $method = static fn(string $name, int $lines): string =>
            "public function $name(): void {\n" . str_repeat("work();\n", $lines - 2) . "}\n";
        $source = static fn(int $lower, int $crossing, int $upper): string =>
            "<?php\nclass Calc {\n" . $method('small', $lower) . $method('boundary', $crossing) . $method('large', $upper) . "}\n";
        $this->writeProjectFile('src/Calc.php', $source(145, 149, 150));
        $this->recordBase();
        $this->writeProjectFile('src/Calc.php', $source(149, 150, 151));

        foreach (['HEAD', 'working-tree'] as $ref) {
            $process = $this->runGruff(['hook', 'src', '--no-config', '--diff', $ref, '--report-size-crossings', '--include-rule=size.method-length']);
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $report = $this->decodeJsonOutput($process);
            self::assertSame([], $report['diagnostics']);
            self::assertIsArray($report['findings']);
            self::assertCount(1, $report['findings']);
            self::assertSame(['Calc::boundary()'], array_column($report['findings'], 'symbol'));
        }

        // Exceeding the scan budget prevents a size comparison, but the user first needs to hear that a file is unreadable.
        $this->writeProjectFile('src/Nul.php', "<?php\n\0\n");
        $process = $this->runGruff(['hook', 'src', '--no-config', '--diff', 'working-tree', '--report-size-crossings', '--deep-scan-budget=1:1']);
        self::assertSame(2, $process->getExitCode());
        $report = $this->decodeJsonOutput($process);
        self::assertIsArray($report['diagnostics']);
        self::assertContains('parse-error', array_column($report['diagnostics'], 'type'));
    }

    /**
     * A branch and tag can name the same commit even when the repository suppresses ambiguity warnings.
     *
     * @return void - The hook refuses the ambiguous size base before reporting any findings.
     * @throws JsonException - If the hook fails to return a machine report.
     */
    public function testHookRejectsAmbiguousSizeBaseWithWarningsDisabled(): void
    {
        $this->recordBase();
        $this->git(['config', 'core.warnAmbiguousRefs', 'false']);
        $this->git(['branch', 'collision']);
        $this->git(['tag', 'collision']);
        $process = $this->runGruff(['hook', 'src', '--no-config', '--diff', 'collision', '--report-size-crossings']);
        self::assertSame(2, $process->getExitCode());
        $report = $this->decodeJsonOutput($process);
        self::assertSame([], $report['findings']);
        self::assertIsArray($report['diagnostics']);
        self::assertSame(['changed-region'], array_column($report['diagnostics'], 'type'));
    }

    /**
     * @return void - Gives the isolated fixture a HEAD for comparisons against later edits.
     */
    private function recordBase(): void
    {
        $this->git(['init', '-q']);
        $this->git(['add', 'src/Calc.php', 'README.md']);
        $this->git(['-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-qm', 'base']);
    }

    /**
     * Verify --fail-on-new rejects a run without a baseline or --diff-vs reference.
     *
     * @return void - Asserts exit 2 and the missing-reference diagnostic.
     */
    public function testErrorsWithoutReferencePoint(): void
    {
        $process = $this->runGruff(['analyse', 'src', '--no-config', '--no-baseline', '--fail-on-new', '--format', 'text']);

        self::assertSame(2, $process->getExitCode());
        self::assertStringContainsString('new-findings gate needs a reference point', $process->getOutput());
    }

    /**
     * Write Calc with documented alpha and an optional beta method that holds enough TODO comments for an error finding.
     *
     * @param bool $shouldIncludeBeta - Whether to add the TODO-crowded beta beside documented alpha.
     *
     * @return void - Writes the Calc source file used by the gate scenarios.
     */
    private function writeCalc(bool $shouldIncludeBeta): void
    {
        $beta = $shouldIncludeBeta
            ? "\n    public function beta(int \$amount): int\n    {\n" . str_repeat("        // TODO: finish this.\n", 11) . "        return \$amount - 1;\n    }\n"
            : '';

        $this->writeProjectFile(
            'src/Calc.php',
            "<?php\n\nnamespace Demo;\n\n/**\n * Calc fixture for the new-findings gate.\n */\nclass Calc\n{\n    /**\n     * Add one to the amount.\n     *\n     * @param int \$amount Amount to increment.\n     * @return int Incremented amount.\n     */\n    public function alpha(int \$amount): int\n    {\n        return \$amount + 1;\n    }\n{$beta}}\n",
        );
    }

    /**
     * Verifies intermediate launch directories rebase stdin patches cleanly and GIT_CEILING_DIRECTORIES blocks parent .git fallback.
     *
     * @return void - Asserts package-relative rebasing and standalone resolution beneath a ceiling directory.
     */
    public function testIntermediateLaunchDirAndGitCeilingRespect(): void
    {
        $this->writeProjectFile('packages/app/composer.json', "{\"name\":\"demo/app\"}\n");
        $this->writeProjectFile('packages/app/src/App.php', "<?php\n// v1\n");
        $this->git(['init', '-q']);
        $this->git(['add', '.']);
        $this->writeProjectFile('packages/app/src/App.php', "<?php\n// v2\n");

        $packages = $this->project . '/packages';
        $app = $packages . '/app';
        $diff = new Process(['git', 'diff', '--relative', '--src-prefix=a/', '--dst-prefix=b/', '-U0', '--', 'app/src/App.php'], $packages);
        $diff->mustRun();

        $provider = new GitDiffProvider();
        $previousCwd = getcwd();
        $previousCeiling = getenv('GIT_CEILING_DIRECTORIES');
        $hadServerCeiling = array_key_exists('GIT_CEILING_DIRECTORIES', $_SERVER);
        $previousServerCeiling = $_SERVER['GIT_CEILING_DIRECTORIES'] ?? null;
        try {
            self::assertTrue(chdir($packages));
            self::assertSame(['src/App.php'], $provider->parseStdinPatch($app, $diff->getOutput())['files']);

            $isolated = $this->project . '/sub/isolated';
            mkdir($isolated, 0777, true);
            $ceiling = realpath($this->project . '/sub');
            self::assertIsString($ceiling);
            putenv('GIT_CEILING_DIRECTORIES=' . $ceiling);
            $_SERVER['GIT_CEILING_DIRECTORIES'] = $ceiling;
            self::assertTrue(chdir($isolated));
            $standalone = "diff --git a/Local.php b/Local.php\n--- a/Local.php\n+++ b/Local.php\n@@ -1 +1 @@\n-a\n+b\n";
            self::assertSame(['Local.php'], $provider->parseStdinPatch($isolated, $standalone)['files']);
        } finally {
            putenv($previousCeiling === false ? 'GIT_CEILING_DIRECTORIES' : 'GIT_CEILING_DIRECTORIES=' . $previousCeiling);
            if ($hadServerCeiling) {
                $_SERVER['GIT_CEILING_DIRECTORIES'] = $previousServerCeiling;
            } else {
                unset($_SERVER['GIT_CEILING_DIRECTORIES']);
            }
            if (is_string($previousCwd)) {
                chdir($previousCwd);
            }
        }
    }

    /**
     * Reads the canonical new-finding total from a report used by the gate scenarios.
     *
     * @param array<string, mixed> $report - Decoded analysis report containing a baseline section.
     *
     * @return int - Number of findings considered new by the configured gate.
     */
    private function newFindingsCount(array $report): int
    {
        $baseline = $report['baseline'] ?? null;
        self::assertIsArray($baseline);
        $count = $baseline['newFindings'] ?? null;
        self::assertIsInt($count);

        return $count;
    }

    /**
     * Reads PHP's named failure-reason extension when a new-findings gate trips.
     *
     * @param array<string, mixed> $report - Decoded v3 analysis document.
     *
     * @return array<string, mixed>|null - Failure reason when the report contains one, otherwise null.
     */
    private function failureReason(array $report): ?array
    {
        $extensions = $report['extensions'] ?? null;
        if (!is_array($extensions)) {
            return null;
        }

        $phpExtensions = $extensions['php'] ?? null;
        if (!is_array($phpExtensions)) {
            return null;
        }

        $topLevel = $phpExtensions['topLevel'] ?? null;
        if (!is_array($topLevel)) {
            return null;
        }

        $failureReason = $topLevel['failureReason'] ?? null;

        return is_array($failureReason) ? $this->decodedJsonObject($failureReason) : null;
    }

    /**
     * Run a gruff-php subprocess rooted at the fixture project and return it completed.
     *
     * @param list<string> $args - CLI arguments passed after the binary.
     *
     * @return Process - Completed process.
     */
    private function runGruff(array $args): Process
    {
        $process = new Process(array_merge([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php'], $args), $this->project);
        $process->run();

        return $process;
    }

    /**
     * Run a git command inside the fixture project.
     *
     * @param list<string> $args - Arguments passed to Git in the fixture project.
     *
     * @return void - Asserts that Git exits successfully in the temporary project.
     */
    private function git(array $args): void
    {
        $process = new Process(array_merge(['git'], $args), $this->project);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    /**
     * Write a fixture file, creating parent directories as needed.
     *
     * @param string $path     - Project-relative file path.
     * @param string $contents - Contents written to the fixture file.
     *
     * @return void - Creates missing parent directories and writes the fixture file.
     */
    private function writeProjectFile(string $path, string $contents): void
    {
        $absolutePath = $this->project . '/' . $path;
        $directory    = dirname($absolutePath);

        if (!is_dir($directory)) {
            self::assertTrue(mkdir($directory, 0777, true));
        }

        file_put_contents($absolutePath, $contents);
    }
}

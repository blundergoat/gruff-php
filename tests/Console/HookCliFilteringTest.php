<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use JsonException;
use Symfony\Component\Process\Process;

/**
 * Checks how rule selection, diff scope and comparisons with a baseline affect gruff.hook.v2 findings.
 * Invalid comparison inputs must produce a diagnostic before the hook can report a clean run.
 */
final class HookCliFilteringTest extends CliTestCase
{
    /**
     * Verify an unsupported selector or missing revision never falls back to a full scan.
     *
     * @return void - Asserts one fatal diagnostic and no findings per refused request.
     * @throws JsonException - When the hook output cannot be decoded.
     */
    public function testSizeCrossingRequiresComparableGitBase(): void
    {
        $tempDir = $this->tempDir();
        try {
            // Only the last request has valid options. It fails when Git tries to resolve HEAD in the temporary directory.
            foreach ([
                [],
                ['--diff', 'staged'],
                ['--diff', 'HEAD..HEAD'],
                ['--diff', 'HEAD...HEAD'],
                ['--diff', 'HEAD^!'],
                ['--diff', 'HEAD^@'],
                ['--diff', 'HEAD^-'],
                ['--diff', 'HEAD^-1'],
                ['--diff', 'HEAD^-12'],
                ['--diff', '-'],
                ['--diff', 'staged', '--diff', 'HEAD'],
                ['--diff=HEAD', '--diff=staged'],
                ['--diff', 'HEAD', '--baseline', 'missing.json'],
                ['--diff', 'HEAD'],
            ] as $options) {
                [$process, $report] = $this->runHook($tempDir, ['hook', '--report-size-crossings', ...$options]);
                self::assertSame(2, $process->getExitCode());
                self::assertSame([], $report['findings'] ?? null);
                $diagnostics = $report['diagnostics'] ?? null;
                self::assertIsArray($diagnostics);
                self::assertCount(1, $diagnostics);
                self::assertIsArray($diagnostics[0]);
                self::assertSame($options === ['--diff', 'HEAD'] ? 'changed-region' : 'usage-error', $diagnostics[0]['type']);
                self::assertSame('fatal', $diagnostics[0]['severity']);
            }
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify that an explicit hook rule replaces the configured pillar selection.
     * Retaining both selections would also run the configured pillar's rules.
     *
     * @return void - Asserts that only waste.empty-method findings remain.
     * @throws JsonException - When the hook output cannot be decoded as JSON.
     */
    public function testHookIncludeRuleNarrowsPastConfiguredPillar(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/gruff-test.yaml', <<<'YAML'
schemaVersion: gruff-php.config.v0.1
selection:
    pillars:
        - size
rules:
    size.file-length:
        threshold: 3
        severity: error
YAML);
            file_put_contents($tempDir . '/Example.php', $this->fileAndSymbolSource());

            [, $report] = $this->runHook($tempDir, [
                'hook',
                'Example.php',
                '--config',
                'gruff-test.yaml',
                '--include-rule',
                'waste.empty-method',
                '--format',
                'json',
            ]);

            $ruleIds = $this->ruleIds($this->findingRows($report));
            self::assertNotContains('size.file-length', $ruleIds);
            self::assertSame(['waste.empty-method'], array_values(array_unique($ruleIds)));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify unknown hook rule filters return an in-band error instead of running zero rules.
     *
     * @return void - Asserts exit code 2, an unknown-rule schema error, and no findings for both filters.
     * @throws JsonException - When the hook output cannot be decoded as JSON.
     */
    public function testHookRejectsUnknownExecutionRuleFilters(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/Example.php', $this->fileAndSymbolSource());

            foreach (['--include-rule', '--exclude-rule'] as $option) {
                [$process, $report] = $this->runHook($tempDir, [
                    'hook',
                    'Example.php',
                    '--no-config',
                    $option,
                    'docs.missing-public-phpdox',
                    '--format',
                    'json',
                ]);

                self::assertSame(2, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

                $config = $report['config'] ?? null;
                self::assertIsArray($config, sprintf('Expected config payload for %s.', $option));
                self::assertFalse($config['schemaOk'] ?? true, sprintf('Expected schema failure for %s.', $option));
                self::assertSame(
                    sprintf('Unknown rule id "docs.missing-public-phpdox" for %s.', $option),
                    is_array($config['error'] ?? null) ? ($config['error']['message'] ?? null) : null,
                    sprintf('Expected unknown-rule message for %s.', $option),
                );
                self::assertSame([], $this->findingRows($report), sprintf('Expected no findings for %s.', $option));
            }
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify that a baseline covering one occurrence leaves one duplicate finding visible.
     * The duplicate findings share a stable identity, so baseline matching must preserve their counts.
     *
     * @return void - Asserts a shared identity, one remaining finding, and an applied baseline.
     * @throws JsonException - When the hook output cannot be decoded as JSON.
     */
    public function testHookDisambiguatesDuplicateLineFindingsForNewOnly(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/gruff-test.yaml', <<<'YAML'
schemaVersion: gruff-php.config.v0.1
selection:
    rules:
        - security.error-suppression
YAML);
            file_put_contents($tempDir . '/E.php', $this->singleSuppressionSource());

            [, $baselineReport] = $this->runHook($tempDir, [
                'hook',
                'E.php',
                '--config',
                'gruff-test.yaml',
                '--format',
                'json',
            ]);
            $this->generateBaseline($tempDir, 'gruff-test.yaml', 'baseline.json');
            self::assertCount(1, $this->findingRows($baselineReport));

            file_put_contents($tempDir . '/E.php', $this->doubleSuppressionSource());
            [, $fullReport] = $this->runHook($tempDir, [
                'hook',
                'E.php',
                '--config',
                'gruff-test.yaml',
                '--format',
                'json',
            ]);
            $fullRows = $this->findingRows($fullReport);
            self::assertCount(2, $fullRows);
            // Baseline v3 matches duplicates by count rather than by naming each one separately: two findings on one
            // declaration share an identity, and a baseline recording one occurrence leaves exactly one of them new.
            self::assertSame($fullRows[0]['stableIdentity'] ?? null, $fullRows[1]['stableIdentity'] ?? null);

            [, $filteredReport] = $this->runHook($tempDir, [
                'hook',
                'E.php',
                '--config',
                'gruff-test.yaml',
                '--baseline',
                'baseline.json',
                '--format',
                'json',
            ]);
            self::assertCount(1, $this->findingRows($filteredReport));
            // A baseline match is reviewed debt, not a changed-region drop, so the run block is what records it.
            self::assertTrue($this->runBaselineBlock($filteredReport)['applied'] ?? false);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Read the applied-baseline block a v2 hook payload reports, so a test can assert what classified the run.
     *
     * @param array<string, mixed> $report - Decoded hook report.
     *
     * @return array<string, mixed> - The run.baseline array; missing or non-array blocks fail assertions, and fields are not validated.
     */
    private function runBaselineBlock(array $report): array
    {
        $runAudit = $report['run'] ?? null;
        self::assertIsArray($runAudit);
        $baseline = $runAudit['baseline'] ?? null;
        self::assertIsArray($baseline);

        /** @var array<string, mixed> $baseline - Decoded JSON object, asserted as an array above. */
        return $baseline;
    }

    /**
     * Run the gruff CLI hook command.
     *
     * @param string       $cwd  - Directory in which the command resolves project files.
     * @param list<string> $args - CLI argv after the binary.
     *
     * @return array{0: Process, 1: array<string, mixed>} - Completed command process and its decoded JSON output.
     * @throws JsonException - When the command output cannot be decoded as JSON.
     */
    private function runHook(string $cwd, array $args): array
    {
        $process = new Process(array_merge([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php'], $args), $cwd);
        $process->run();

        return [$process, $this->decodeJsonOutput($process)];
    }

    /**
     * Read the report's findings array after asserting only its outer array shape.
     *
     * @param array<string, mixed> $report - Hook payload whose findings field is asserted.
     *
     * @return list<array<string, mixed>> - Rows read from the report's findings field after its array assertion.
     */
    private function findingRows(array $report): array
    {
        $findings = $report['findings'] ?? null;
        self::assertIsArray($findings);

        /** @var list<array<string, mixed>> $findings - Decoded JSON finding rows, asserted as an array above. */
        return $findings;
    }

    /**
     * Extract rule ids from finding rows.
     *
     * @param list<array<string, mixed>> $findings - Rows whose ruleId fields are extracted.
     *
     * @return list<string> - Rule IDs in row order, with empty strings for missing or non-string IDs.
     */
    private function ruleIds(array $findings): array
    {
        return array_map(
            static fn(array $finding): string => is_string($finding['ruleId'] ?? null) ? $finding['ruleId'] : '',
            $findings,
        );
    }

    /**
     * Generate a baseline through analyse so hook tests use the public baseline-writing path.
     *
     * @param string $cwd          - Project directory the baseline is generated in.
     * @param string $configFile   - Config the generating scan runs under, so the baseline covers the same rules.
     * @param string $baselineFile - Project-relative destination for the generated baseline.
     *
     * @return void - Asserts that the generating scan wrote the requested baseline file.
     */
    private function generateBaseline(string $cwd, string $configFile, string $baselineFile): void
    {
        $process = new Process([
            PHP_BINARY,
            self::PROJECT_ROOT . '/bin/gruff-php',
            'analyse',
            '.',
            '--config',
            $configFile,
            '--generate-baseline',
            $baselineFile,
        ], $cwd);
        $process->run();

        // Findings can cause a nonzero exit after generation succeeds, so check the file directly.
        self::assertFileExists($cwd . '/' . $baselineFile, $process->getErrorOutput());
    }

    /**
     * PHP fixture with two empty methods, used to test configured pillar and explicit rule selection.
     *
     * @return string - Fixture text written to Example.php for the rule-selection tests.
     */
    private function fileAndSymbolSource(): string
    {
        return <<<'PHP'
<?php

final class Example
{
    public function ok(): void
    {
    }

    public function empty(): void
    {
    }
}
PHP;
    }

    /**
     * Source with one error-suppression operator.
     *
     * @return string - Fixture text written to E.php before generating the baseline.
     */
    private function singleSuppressionSource(): string
    {
        return <<<'PHP'
<?php

function reader(): void
{
    $first = @file_get_contents('a');
}
PHP;
    }

    /**
     * Verify `hook <dir> --diff -` skips parsing unrelated syntax-broken files when a diff selects nothing under `<dir>`.
     *
     * @return void - Asserts fatal parse on unscoped `hook pkg`, clean exit 0 on zero-match patches, and exit 2 on malformed input.
     */
    public function testHookDirectoryDiffStdinSkipsBrokenFileWhenDiffSelectsNothing(): void
    {
        $project = $this->tempDir();

        try {
            mkdir($project . '/pkg', 0o777, true);
            mkdir($project . '/other', 0o777, true);
            file_put_contents($project . '/pkg/Clean.php', "<?php\n\ndeclare(strict_types=1);\n");
            file_put_contents($project . '/pkg/Broken.php', "<?php\nfunction broken( {\n");
            file_put_contents($project . '/other/Outside.php', "<?php\n\ndeclare(strict_types=1);\n");

            // Confirm unscoped `hook pkg` fails with a fatal parse diagnostic so zero-match skips are not vacuous.
            $unscoped = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'hook', '--no-config', '--format', 'json', 'pkg'], $project);
            $unscoped->run();
            self::assertSame(2, $unscoped->getExitCode(), $unscoped->getErrorOutput());
            $unscopedPayload = $this->decodeJsonOutput($unscoped);
            self::assertNotEmpty($unscopedPayload['diagnostics'] ?? []);

            $deletionPatch = "diff --git a/pkg/Removed.php b/pkg/Removed.php\ndeleted file mode 100644\n--- a/pkg/Removed.php\n+++ /dev/null\n@@ -1 +0,0 @@\n-<?php\n";
            $outsidePatch  = "diff --git a/other/Outside.php b/other/Outside.php\n--- a/other/Outside.php\n+++ b/other/Outside.php\n@@ -1 +1 @@\n-<?php\n+<?php\n";

            foreach (['', $deletionPatch, $outsidePatch] as $patch) {
                $process = new Process([
                    PHP_BINARY,
                    self::PROJECT_ROOT . '/bin/gruff-php',
                    'hook',
                    '--no-config',
                    '--diff',
                    '-',
                    '--format',
                    'json',
                    '--fail-on-diagnostics',
                    'pkg',
                ], $project);
                $process->setInput($patch);
                $process->run();

                self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
                $payload = $this->decodeJsonOutput($process);
                $run     = $payload['run'] ?? null;
                self::assertIsArray($run);
                self::assertSame(0, $run['analysedFiles'] ?? null);
                self::assertSame([], $payload['findings'] ?? null);
                self::assertSame([], $payload['diagnostics'] ?? null);
            }

            // Malformed stdin input must still fail closed with exit 2 and a fatal changed-region diagnostic.
            $malformed = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'hook', '--no-config', '--diff', '-', '--format', 'json', 'pkg'], $project);
            $malformed->setInput("upstream patch unavailable\n");
            $malformed->run();
            self::assertSame(2, $malformed->getExitCode(), $malformed->getErrorOutput());
            $malformedPayload = $this->decodeJsonOutput($malformed);
            self::assertSame([], $malformedPayload['findings'] ?? null);
            $diagnostics = $malformedPayload['diagnostics'] ?? null;
            self::assertIsArray($diagnostics);
            $firstDiagnostic = $diagnostics[0] ?? null;
            self::assertIsArray($firstDiagnostic);
            self::assertSame('changed-region', $firstDiagnostic['type'] ?? null);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * A patch narrows directory scans in hook and analyse without turning ignored files into explicit operands.
     *
     * @return void - Checks vendor and Git exclusions, plus a fatal missing-path error from hook even with an empty patch.
     */
    public function testHookDiffHonoursDirectoryIgnoresAndMissingOperandDiagnostics(): void
    {
        $project = $this->tempDir();

        try {
            mkdir($project . '/vendor', 0o777, true);
            file_put_contents($project . '/.gitignore', "vendor/\n");
            file_put_contents($project . '/vendor/autoload.php', "<?php\nfunction bad(\$x) { eval(\$x); }\n");

            $vendorPatch = "diff --git a/vendor/autoload.php b/vendor/autoload.php\n--- a/vendor/autoload.php\n+++ b/vendor/autoload.php\n@@ -1,2 +1,2 @@\n <?php\n-function bad(\$x) { eval(\$x); }\n+function bad(\$x) { eval(\$x); }\n";
            $vendorRun = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'hook', '--no-config', '--diff', '-', '--format', 'json', '.'], $project);
            $vendorRun->setInput($vendorPatch);
            $vendorRun->run();
            self::assertSame(0, $vendorRun->getExitCode(), $vendorRun->getErrorOutput());
            $vendorPayload = $this->decodeJsonOutput($vendorRun);
            $vendorRunInfo = $vendorPayload['run'] ?? null;
            self::assertIsArray($vendorRunInfo);
            self::assertSame(0, $vendorRunInfo['analysedFiles'] ?? null);
            self::assertSame([], $vendorPayload['findings'] ?? null);

            // `analyse . --diff -` in a Git repo must keep .gitignore-ignored files excluded instead of promoting them to explicit operands.
            (new Process(['git', 'init', '-q'], $project))->mustRun();
            mkdir($project . '/ignored-only', 0o777, true);
            file_put_contents($project . '/.gitignore', "vendor/\nignored-only/\n");
            file_put_contents($project . '/ignored-only/bad.php', "<?php\nfunction bad(\$x) { eval(\$x); }\n");
            $ignoredPatch = "diff --git a/ignored-only/bad.php b/ignored-only/bad.php\n--- a/ignored-only/bad.php\n+++ b/ignored-only/bad.php\n@@ -1,2 +1,2 @@\n <?php\n-function bad(\$x) { eval(\$x); }\n+function bad(\$x) { eval(\$x); }\n";
            $analyseIgnored = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', '--no-config', '--diff', '-', '--format', 'json', '.'], $project);
            $analyseIgnored->setInput($ignoredPatch);
            $analyseIgnored->run();
            self::assertSame(0, $analyseIgnored->getExitCode(), $analyseIgnored->getErrorOutput());
            $analysePayload = $this->decodeJsonOutput($analyseIgnored);
            self::assertSame(0, $this->decodedJsonObjectAt($analysePayload, 'paths')['analysedFiles']);
            self::assertSame([], $analysePayload['findings'] ?? null);

            $missingRun = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'hook', '--no-config', '--diff', '-', '--format', 'json', 'missing-file.php'], $project);
            $missingRun->setInput('');
            $missingRun->run();
            self::assertSame(2, $missingRun->getExitCode(), $missingRun->getErrorOutput());
            $missingPayload = $this->decodeJsonOutput($missingRun);
            $missingDiags = $missingPayload['diagnostics'] ?? null;
            self::assertIsArray($missingDiags);
            $firstDiag = $missingDiags[0] ?? null;
            self::assertIsArray($firstDiag);
            self::assertSame('missing-path', $firstDiag['type'] ?? null);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Source with two error-suppression operators sharing one message.
     *
     * @return string - Fixture text written to E.php after the single-finding baseline is recorded.
     */
    private function doubleSuppressionSource(): string
    {
        return <<<'PHP'
<?php

function reader(): void
{
    $first  = @file_get_contents('a');
    $second = @file_get_contents('b');
}
PHP;
    }
}

<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use JsonException;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

/**
 * Covers analyse CLI diff scopes and hook changed-range failures.
 * Checks malformed-scope diagnostics, symbol and file filtering, and suppression counts.
 * Uses temporary PHP fixtures to compare full scans with scoped reports.
 */
final class AnalyseCliDiffTest extends CliTestCase
{
    /**
     * When PHP cannot run the Git comparison, both commands must refuse the scan even if the requested file exists.
     * An empty patch needs no Git process.
     *
     * @param string $function - PHP function disabled for this CLI process.
     *
     * @return void - Distinguishes a failed comparison, a clean empty patch and a discovery failure in both JSON reports.
     * @throws JsonException - If the CLI fails to produce valid JSON.
     */
    #[TestWith(['proc_close'])]
    #[TestWith(['stream_select'])]
    #[TestWith(['stream_set_blocking'])]
    #[TestWith(['proc_get_status'])]
    #[TestWith(['proc_open'])]
    #[TestWith(['proc_terminate'])]
    public function testRestrictedPhpRefusesGitScope(string $function): void
    {
        if ($function === 'proc_terminate' && PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Symfony stops Windows processes with taskkill.');
        }
        $project = $this->tempDir();
        try {
            file_put_contents($project . '/Example.php', "<?php\n");
            $cli = [PHP_BINARY, '-d', 'disable_functions=' . $function, self::PROJECT_ROOT . '/bin/gruff-php'];
            foreach (['analyse', 'hook'] as $command) {
                $process = new Process([...$cli, $command, 'Example.php', '--format=json', '--no-config', '--diff=working-tree'], $project);
                $process->run();
                self::assertSame(2, $process->getExitCode(), $command . $process->getErrorOutput());
                $report = $this->decodeJsonOutput($process);
                $counts = $this->decodedJsonObjectAt($report, $command === 'hook' ? 'run' : 'summary');
                self::assertSame(0, $counts['analysedFiles'], $command);
                self::assertIsArray($report['diagnostics'], $command);
                self::assertSame(['changed-region'], array_column($report['diagnostics'], 'type'), $command);
                if ($command === 'hook') {
                    self::assertSame(['fatal'], array_column($report['diagnostics'], 'severity'), $command);
                } else {
                    self::assertSame([true], array_column($report['diagnostics'], 'invalidatesRun'), $command);
                }
                self::assertStringContainsString($function, $process->getOutput(), $command);

                $emptyPatchRun = new Process([...$cli, $command, 'Example.php', '--format=json', '--no-config', '--diff=-'], $project, null, '');
                $emptyPatchRun->mustRun();
                $payload = $this->decodeJsonOutput($emptyPatchRun);
                self::assertSame([], $payload['diagnostics']);
                self::assertSame(0, $this->decodedJsonObjectAt($payload, $command === 'hook' ? 'run' : 'summary')['analysedFiles']);

                if (in_array($function, ['proc_terminate', 'proc_get_status', 'proc_open'], true)) {
                    $patch = "--- Example.php\n+++ Example.php\n@@ -1 +1 @@\n-a\n+b\n";
                    // This patch parses without Git, but directory discovery still needs to check Git ignores.
                    $plainPatchRun = new Process([...$cli, $command, '--format=json', '--no-config', '--diff=-'], $project, null, $patch);
                    $plainPatchRun->run();
                    self::assertSame(2, $plainPatchRun->getExitCode(), $plainPatchRun->getErrorOutput());
                    $refusal = $this->decodeJsonOutput($plainPatchRun);
                    self::assertIsArray($refusal['diagnostics']);
                    self::assertSame(['source-discovery'], array_column($refusal['diagnostics'], 'type'));
                }
            }
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * A refused diff cannot resolve baseline entries, append scores or widen discovery.
     * @return void - Asserts the failed scan has no discovered files or history changes.
     */
    public function testRefusedDiffLeavesHistoryAndReviewedStateAlone(): void
    {
        $tempDir = $this->tempDir();
        try {
            file_put_contents($tempDir . '/Example.php', "<?php\necho 1;\n");
            $command = [PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', '--no-config', '--format=json', '--fail-on=none'];
            $generate = new Process([...$command, '--generate-baseline=reviewed.json'], $tempDir);
            $generate->mustRun();
            $process = new Process([...$command, '--diff=staged', '--baseline=reviewed.json', '--history-file=history.json'], $tempDir);
            $process->run();
            self::assertSame(2, $process->getExitCode());
            $report = $this->decodeJsonOutput($process);
            self::assertIsArray($report['summary']);
            self::assertIsArray($report['diagnostics']);
            self::assertIsArray($report['baseline']);
            self::assertSame(0, $report['summary']['discoveredFiles']);
            self::assertSame(['changed-region'], array_column($report['diagnostics'], 'type'));
            self::assertGreaterThan(0, $report['baseline']['entries']);
            self::assertSame('not-evaluated-diff-scope', $report['baseline']['staleEvaluation']);
            self::assertSame(0, $report['baseline']['resolvedFindings']);
            self::assertFileDoesNotExist($tempDir . '/history.json');
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Check that discovering a project root above the launch directory still requires explicit range operands.
     * @return void - Both commands reject line ranges with no matching file argument.
     */
    public function testImplicitLaunchDirectoryCannotSupplyRangeOperands(): void
    {
        $tempDir = $this->tempDir();
        try {
            file_put_contents($tempDir . '/composer.json', '{}');
            mkdir($tempDir . '/src');
            // Both commands must reject an implicit launch directory where an explicit changed-range operand is required.
            foreach (['analyse', 'hook'] as $command) {
                $process = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', $command, '--changed-ranges=1-5'], $tempDir . '/src');
                $process->run();
                self::assertSame(2, $process->getExitCode());
                self::assertStringContainsString('--changed-ranges requires at least one file path.', $process->getOutput() . $process->getErrorOutput());
            }
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify analyse command reports non Git diff mode clearly.
     *
     * @return void - Asserts exit code 2, a changed-region error, and zero reported findings.
     */
    public function testAnalyseCommandReportsNonGitDiffModeClearly(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/Example.php', "<?php\n\nfinal class Example\n{\n    public function run(): void {}\n}\n");

            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'analyse',
                                       '.',
                                       '--diff',
                                       'unstaged',
                                       '--fail-on',
                                       'none',
                                   ], $tempDir);
            $process->run();

            self::assertSame(2, $process->getExitCode());
            // An unreadable scope must fail without publishing findings from a wider scan.

            self::assertStringContainsString('[CHANGED-REGION]', $process->getOutput());
            self::assertStringContainsString('Diff mode requires a git working tree.', $process->getOutput());
            self::assertStringContainsString('Findings: 0 total', $process->getOutput());
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify malformed and empty hook ranges produce one fatal changed-region diagnostic.
     *
     * @return void - Asserts exit code 2, the fatal diagnostic type, and an empty findings list for both inputs.
     */
    public function testHookNamesAnUnreadableChangedRangeWithTheFamilyType(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/Example.php', "<?php\n\nfinal class Example\n{\n    public function run(): void {}\n}\n");

            // An empty value is unreadable for the same reason a garbled one is: the caller asked for a scoped
            // run and named no range, so reading it as "no filter" would widen the hook to the whole tree.
            foreach (['=abc', ''] as $ranges) {
                $process = new Process([
                                           PHP_BINARY,
                                           self::PROJECT_ROOT . '/bin/gruff-php',
                                           'hook',
                                           'Example.php',
                                           '--no-config',
                                           '--changed-ranges',
                                           $ranges,
                                       ], $tempDir);
                $process->run();

                self::assertSame(2, $process->getExitCode(), $process->getErrorOutput());
                $payload = $this->decodeJsonOutput($process);
                self::assertIsArray($payload['diagnostics'], $ranges);
                self::assertSame(['changed-region'], array_column($payload['diagnostics'], 'type'), $ranges);
                self::assertSame(['fatal'], array_column($payload['diagnostics'], 'severity'), $ranges);
                self::assertSame([], $payload['findings'], $ranges);
            }
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify malformed or empty --changed-ranges values fail without returning findings.
     * Refusing these values prevents dropping the requested line filter for Example.php.
     *
     * @return void - Asserts exit code 2, one changed-region diagnostic, and no findings for either invalid value.
     */
    public function testAnalyseCommandRefusesChangedRangesItCannotScope(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/Example.php', "<?php\n\nfinal class Example\n{\n    public function run(): void {}\n}\n");

            foreach (['=abc', ''] as $ranges) {
                $process = new Process([
                                           PHP_BINARY,
                                           self::PROJECT_ROOT . '/bin/gruff-php',
                                           'analyse',
                                           'Example.php',
                                           '--no-config',
                                           '--no-baseline',
                                           '--changed-ranges',
                                           $ranges,
                                           '--format',
                                           'json',
                                           '--fail-on',
                                           'none',
                                       ], $tempDir);
                $process->run();

                self::assertSame(2, $process->getExitCode(), $process->getErrorOutput());
                $report = $this->decodeJsonOutput($process);
                self::assertIsArray($report['diagnostics'], $ranges);
                self::assertSame(['changed-region'], array_column($report['diagnostics'], 'type'), $ranges);
                self::assertSame([], $report['findings'], $ranges);
            }
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify symbol scope retains the changed method and omits the untouched method.
     *
     * @return void - Asserts both symbol membership checks and a positive suppression count.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    public function testAnalyseCommandChangedRangesUsesSymbolScopeAndSuppressedCount(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/Example.php', $this->changedRegionSource());

            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'analyse',
                                       'Example.php',
                                       '--changed-ranges',
                                       '11-11',
                                       '--format',
                                       'json',
                                       '--fail-on',
                                       'none',
                                       '--no-config',
                                   ], $tempDir);
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

            $report   = $this->decodeJsonOutput($process);
            $findings = $report['findings'] ?? null;

            self::assertIsArray($findings);
            /** @var list<array{symbol?: string|null}> $findings - Decoded finding rows used for symbol extraction. */
            self::assertGreaterThanOrEqual(1, $this->suppressedCount($report));
            self::assertContains('Example::changed()', $this->symbolsFromJsonFindings($findings));
            self::assertNotContains('Example::unchanged()', $this->symbolsFromJsonFindings($findings));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify a unified diff supplied on stdin selects stdin mode and suppresses findings.
     *
     * @return void - Asserts a successful run, stdin diff metadata, and a positive suppression count.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    public function testAnalyseCommandDiffStdinParsesUnifiedDiff(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/Example.php', $this->changedRegionSource());

            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'analyse',
                                       'Example.php',
                                       '--diff',
                                       '-',
                                       '--format',
                                       'json',
                                       '--fail-on',
                                       'none',
                                       '--no-config',
                                   ], $tempDir);
            $process->setInput(<<<'PATCH'
diff --git a/Example.php b/Example.php
--- a/Example.php
+++ b/Example.php
@@ -10,0 +11,1 @@
+        echo 'new';
PATCH
            );
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

            $report = $this->decodeJsonOutput($process);
            $diff   = $report['diff'] ?? null;

            self::assertIsArray($diff);
            self::assertSame('stdin', $diff['mode'] ?? null);
            self::assertGreaterThanOrEqual(1, $this->suppressedCount($report));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify analyse refuses stdin text that is not a patch, such as an upstream command's error message.
     *
     * @return void - Asserts exit code 2, one changed-region diagnostic, and no findings.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    public function testAnalyseCommandRefusesStdinThatIsNotAPatch(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/Example.php', $this->changedRegionSource());

            $process = $this->stdinDiffProcess($tempDir, 'analyse', "upstream patch unavailable\n");
            $process->run();

            self::assertSame(2, $process->getExitCode(), $process->getErrorOutput());
            $report = $this->decodeJsonOutput($process);
            self::assertIsArray($report['diagnostics']);
            self::assertSame(['changed-region'], array_column($report['diagnostics'], 'type'));
            self::assertSame([], $report['findings']);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify an empty patch and a rename-only patch on stdin stay valid input.
     *
     * @return void - Asserts exit code 0, stdin diff mode, and no changed-region diagnostic for each patch.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    public function testAnalyseCommandAcceptsEmptyAndRenameOnlyStdinPatches(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/Example.php', $this->changedRegionSource());
            $renameOnly = "diff --git a/Old.php b/Example.php\nsimilarity index 100%\nrename from Old.php\nrename to Example.php\n";

            // A clean git diff prints nothing, and a pure rename carries no hunk; neither is a failed upstream command.
            foreach (['empty' => '', 'rename-only' => $renameOnly] as $case => $patch) {
                $process = $this->stdinDiffProcess($tempDir, 'analyse', $patch);
                $process->run();

                self::assertSame(0, $process->getExitCode(), $case . ': ' . $process->getErrorOutput());
                $report = $this->decodeJsonOutput($process);
                $diff   = $report['diff'] ?? null;
                self::assertIsArray($diff, $case);
                self::assertSame('stdin', $diff['mode'] ?? null, $case);
                self::assertIsArray($report['diagnostics'], $case);
                self::assertNotContains('changed-region', array_column($report['diagnostics'], 'type'), $case);
            }
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify a patch whose path holds a UTF-8 character containing byte 0x85, such as `ą`, stays valid stdin input.
     *
     * @return void - Asserts exit code 0, stdin diff mode, and no changed-region diagnostic.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    public function testAnalyseCommandAcceptsStdinPatchWithNonAsciiPath(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/Example.php', $this->changedRegionSource());
            $patch = "diff --git a/\u{105}.php b/\u{105}.php\n--- a/\u{105}.php\n+++ b/\u{105}.php\n@@ -1,0 +2,1 @@\n+// note\n";

            $process = $this->stdinDiffProcess($tempDir, 'analyse', $patch);
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $report = $this->decodeJsonOutput($process);
            $diff   = $report['diff'] ?? null;
            self::assertIsArray($diff);
            self::assertSame('stdin', $diff['mode'] ?? null);
            self::assertIsArray($report['diagnostics']);
            self::assertNotContains('changed-region', array_column($report['diagnostics'], 'type'));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * The leading space in ` App.php` belongs to its name. Trimming it would select the sibling with a syntax error.
     *
     * @return void - Both commands select the exact destination even when its unspaced sibling is broken.
     * @throws JsonException - If the command fails to return a machine report.
     */
    public function testPlainPatchPreservesTheSelectedFileName(): void
    {
        $project = $this->tempDir();
        try {
            file_put_contents($project . '/ App.php', "<?php\n@strlen('example');\n");
            file_put_contents($project . '/App.php', "<?php function broken( {\n");
            if (DIRECTORY_SEPARATOR === '/') {
                file_put_contents($project . '/a:b.php', '<?php');
            }
            $patch = "--- ./ App.php\n+++ \"./ App.php\"\n@@ -1,0 +2 @@\n+@strlen('example');\n";
            foreach (['analyse', 'hook'] as $command) {
                $process = new Process([
                    PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', $command, '--no-config', '--format=json',
                    '--fail-on=none', '--include-rule=security.error-suppression', '--diff=-',
                ], $project, null, $patch);
                $process->mustRun();
                $report = $this->decodeJsonOutput($process);
                self::assertSame(1, $this->decodedJsonObjectAt($report, $command === 'hook' ? 'run' : 'summary')['analysedFiles']);
                self::assertSame([], $report['diagnostics']);
                self::assertSame([' App.php'], array_column($this->findingRows($report), 'file'));
                if ($command === 'analyse') {
                    self::assertSame([' App.php'], $this->decodedJsonObjectAt($report, 'paths', 'extensions', 'php', 'paths')['scanned']);
                }
            }
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * A patch can select no eligible sources while the caller still needs to know which operands were ignored or missing.
     *
     * @return void - Checks the path counts and the empty-analysis diagnostic for a range on an unsupported file.
     * @throws JsonException - If either CLI response is invalid.
     */
    public function testDiffRetainsDiscoveryDiagnosticsAndCounts(): void
    {
        $project = $this->tempDir();
        try {
            file_put_contents($project . '/.gruff-php.yaml', "schemaVersion: gruff-php.config.v0.1\npaths:\n  ignore:\n    - Skip.php\n");
            file_put_contents($project . '/Skip.php', '<?php');
            $cli = [PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', '--format=json', '--no-cache'];
            $patch = "--- ./Skip.php\n+++ ./Skip.php\n@@ -1 +1 @@\n-a\n+b\n";
            $scan = new Process([...$cli, '--diff=-', 'Skip.php', 'Missing.php'], $project, null, $patch);
            $scan->run();
            self::assertSame(2, $scan->getExitCode(), $scan->getErrorOutput());
            $paths = $this->decodedJsonObjectAt($this->decodeJsonOutput($scan), 'paths');
            self::assertSame(0, $paths['analysedFiles']);
            self::assertSame(['Skip.php'], $paths['ignoredPaths']);
            self::assertIsArray($paths['details']);
            self::assertSame(['Skip.php'], array_column($paths['details'], 'path'));
            self::assertSame(['Missing.php'], $paths['missingPaths']);

            file_put_contents($project . '/Other.bin', '');
            $rangeRun = new Process([...$cli, '--changed-ranges=1-1', 'Other.bin'], $project);
            $rangeRun->mustRun();
            $report = $this->decodeJsonOutput($rangeRun);
            self::assertIsArray($report['diagnostics']);
            self::assertSame(['empty-analysis'], array_column($report['diagnostics'], 'type'));
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify a piped patch keeps its UTF-8 file and source line through changed-region filtering.
     *
     * @return void - Asserts exit code 0 and one finding on Wąż.php at line 2.
     * @throws JsonException - If the report is not JSON.
     */
    public function testPipedPatchKeepsTheAccentedPathAndFinding(): void
    {
        $tempDir = $this->tempDir();

        try {
            $file  = 'Wąż.php';
            $line  = '$length = @strlen("ą");';
            $patch = "--- a/$file\n+++ b/$file\n@@ -1,0 +2,1 @@\n+$line\n";
            file_put_contents($tempDir . '/' . $file, "<?php\n$line\n");
            $process = new Process([
                PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse',
                '--no-config', '--no-baseline', '--format=json', '--fail-on=none',
                '--include-rule=security.error-suppression', '--diff=-', '.',
            ], $tempDir, null, $patch);
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $findings = $this->findingRows($this->decodeJsonOutput($process));
            self::assertSame([$file], array_column($findings, 'file'));
            self::assertSame([2], array_column($findings, 'line'));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify `hook --diff -` takes the dash as the diff value and reads stdin, matching the findings of `hook --diff=-`.
     *
     * @return void - Asserts exit code 0 for both spellings, identical findings, and one finding at line 2.
     * @throws JsonException - If the report is not JSON.
     */
    public function testHookConsumesTheDashAsADiffValue(): void
    {
        $tempDir = $this->tempDir();

        try {
            $line = '$length = @strlen("ą");';
            file_put_contents($tempDir . '/Example.php', "<?php\n$line\n");
            $patch = "--- a/Example.php\n+++ b/Example.php\n@@ -1,0 +2,1 @@\n+$line\n";
            $results = [];
            foreach ([['--diff=-'], ['--diff', '-']] as $diffFlags) {
                $process = new Process([
                    PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'hook',
                    '--no-config', '--include-rule=security.error-suppression', ...$diffFlags,
                ], $tempDir, null, $patch);
                $process->run();

                self::assertSame(0, $process->getExitCode(), $process->getOutput());
                $report = $this->decodeJsonOutput($process);
                $results[] = $this->findingRows($report);
            }
            self::assertSame($results[0], $results[1]);
            self::assertSame([2], array_column($results[1], 'line'));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify the hook refuses stdin text that is not a patch with the family's fatal changed-region diagnostic.
     *
     * @return void - Asserts exit code 2, one fatal changed-region diagnostic, and no findings.
     * @throws JsonException - If decoding the hook JSON payload fails.
     */
    public function testHookRefusesStdinThatIsNotAPatch(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/Example.php', $this->changedRegionSource());

            $process = $this->stdinDiffProcess($tempDir, 'hook', "upstream patch unavailable\n");
            $process->run();

            self::assertSame(2, $process->getExitCode(), $process->getErrorOutput());
            $payload = $this->decodeJsonOutput($process);
            self::assertIsArray($payload['diagnostics']);
            self::assertSame(['changed-region'], array_column($payload['diagnostics'], 'type'));
            self::assertSame(['fatal'], array_column($payload['diagnostics'], 'severity'));
            $messages = array_column($payload['diagnostics'], 'message');
            self::assertIsString($messages[0] ?? null);
            self::assertStringContainsString('did not contain a unified diff', $messages[0]);
            self::assertSame([], $payload['findings']);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify changed-ranges accounting reconciles with full-file intra-file findings.
     *
     * @return void - Asserts two full-scan findings equal one retained finding plus one suppressed finding.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    public function testAnalyseCommandChangedRangesReconcilesIntraFileFindings(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/gruff-test.yaml', $this->ruleSelectionConfig(['waste.empty-method']));
            file_put_contents($tempDir . '/Example.php', $this->multiMethodIntraFileSource());

            $fullReport = $this->runJsonAnalyse($tempDir, [
                'analyse',
                'Example.php',
                '--config',
                'gruff-test.yaml',
                '--no-baseline',
                '--format',
                'json',
                '--fail-on',
                'none',
            ]);
            $fullFindings = $this->findingRows($fullReport);
            self::assertCount(2, $fullFindings);

            $scopedReport = $this->runJsonAnalyse($tempDir, [
                'analyse',
                'Example.php',
                '--config',
                'gruff-test.yaml',
                '--no-baseline',
                '--changed-ranges',
                '5-5',
                '--changed-scope',
                'symbol',
                '--format',
                'json',
                '--fail-on',
                'none',
            ]);

            $findings = $this->findingRows($scopedReport);
            self::assertCount(1, $findings);
            self::assertSame(1, $this->suppressedCount($scopedReport));
            self::assertSame(1, $this->diffSuppressedCount($scopedReport));
            self::assertSame(
                count($fullFindings),
                count($findings) + $this->suppressedCount($scopedReport),
            );
            self::assertSame('Example::first()', $findings[0]['symbol'] ?? null);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify symbol scope treats file and class aggregate findings as anchor-local, while method findings still follow their changed symbol.
     *
     * @return void - Asserts only the two method-size rule IDs remain and both suppression counts equal four.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    public function testAnalyseCommandChangedRangesSymbolScopeSuppressesAggregateFindingsAwayFromAnchors(): void
    {
        $tempDir = $this->tempDir();

        try {
            $this->writeSizeAggregateFixture($tempDir);

            $report = $this->runChangedScopeAnalyse($tempDir, '30-30', 'symbol');

            $ruleIds            = $this->ruleIdsFromJsonFindings($this->findingRows($report));
            $expectedSuppressed = 4;

            self::assertSame(['size.method-length', 'size.parameter-count'], $ruleIds);
            self::assertSame($expectedSuppressed, $this->suppressedCount($report));
            self::assertSame($expectedSuppressed, $this->diffSuppressedCount($report));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify aggregate findings survive symbol scope when the edit touches their representative anchor.
     *
     * @return void - Asserts the file-length rule at the file anchor and three class rules at the class anchor.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    public function testAnalyseCommandChangedRangesSymbolScopeKeepsAggregateFindingOnAnchorEdit(): void
    {
        $tempDir = $this->tempDir();

        try {
            $this->writeSizeAggregateFixture($tempDir);

            $fileAnchorReport = $this->runChangedScopeAnalyse($tempDir, '1-1', 'symbol');
            self::assertSame(['size.file-length'], $this->ruleIdsFromJsonFindings($this->findingRows($fileAnchorReport)));

            $classAnchorReport = $this->runChangedScopeAnalyse($tempDir, '7-7', 'symbol');
            self::assertSame(
                [
                    'size.class-length',
                    'size.property-count',
                    'size.public-method-count',
                ],
                $this->ruleIdsFromJsonFindings($this->findingRows($classAnchorReport)),
            );
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify file scope retains all six size-rule findings for a changed line inside the class.
     *
     * @return void - Asserts all expected rule IDs and zero suppression in both count fields.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    public function testAnalyseCommandChangedRangesFileScopeKeepsAggregateSpanFindings(): void
    {
        $tempDir = $this->tempDir();

        try {
            $this->writeSizeAggregateFixture($tempDir);

            $report = $this->runChangedScopeAnalyse($tempDir, '30-30', 'file');

            self::assertSame(
                [
                    'size.file-length',
                    'size.class-length',
                    'size.property-count',
                    'size.public-method-count',
                    'size.method-length',
                    'size.parameter-count',
                ],
                $this->ruleIdsFromJsonFindings($this->findingRows($report)),
            );
            self::assertSame(0, $this->suppressedCount($report));
            self::assertSame(0, $this->diffSuppressedCount($report));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify full scans still report whole-file findings when changed-region filtering is inactive.
     *
     * @return void - Asserts that the full scan reports only the file-length rule.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    public function testAnalyseCommandFullScanStillReportsFileLengthFinding(): void
    {
        $tempDir = $this->tempDir();

        try {
            $this->writeFileLengthFixture($tempDir);

            $report = $this->runJsonAnalyse($tempDir, [
                'analyse',
                'Example.php',
                '--config',
                'gruff-test.yaml',
                '--no-baseline',
                '--format',
                'json',
                '--fail-on',
                'none',
            ]);

            self::assertSame(['size.file-length'], $this->ruleIdsFromJsonFindings($this->findingRows($report)));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify file-aggregate TODO density uses its first-marker anchor rather than the enclosing class span.
     *
     * @return void - Asserts suppression away from the anchor, retention at the anchor, and retention in file scope.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    public function testAnalyseCommandChangedRangesSymbolScopeUsesTodoDensityAnchor(): void
    {
        $tempDir = $this->tempDir();

        try {
            $this->writeTodoDensityFixture($tempDir);

            $outOfAnchorReport = $this->runChangedScopeAnalyse($tempDir, '12-12', 'symbol');
            self::assertSame([], $this->findingRows($outOfAnchorReport));
            self::assertSame(1, $this->suppressedCount($outOfAnchorReport));
            self::assertSame(1, $this->diffSuppressedCount($outOfAnchorReport));

            $anchorReport = $this->runChangedScopeAnalyse($tempDir, '9-9', 'symbol');
            self::assertSame(['docs.todo-density'], $this->ruleIdsFromJsonFindings($this->findingRows($anchorReport)));
            self::assertSame(0, $this->suppressedCount($anchorReport));

            $fileScopeReport = $this->runChangedScopeAnalyse($tempDir, '12-12', 'file');
            self::assertSame(['docs.todo-density'], $this->ruleIdsFromJsonFindings($this->findingRows($fileScopeReport)));
            self::assertSame(0, $this->suppressedCount($fileScopeReport));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Extract symbol strings from JSON finding rows.
     *
     * @param list<array<string, mixed>> $findings - Finding rows decoded from the CLI JSON report.
     *
     * @return list<string> - symbol names of findings that carry one, in finding order; entries without a string symbol are omitted
     */
    private function symbolsFromJsonFindings(array $findings): array
    {
        $symbols = [];

        foreach ($findings as $finding) {
            if (is_string($finding['symbol'] ?? null)) {
                $symbols[] = $finding['symbol'];
            }
        }

        return $symbols;
    }

    /**
     * Extract rule ids from JSON finding rows.
     *
     * @param list<array<string, mixed>> $findings - Finding rows decoded from the CLI JSON report.
     *
     * @return list<string> - Rule IDs in finding order; rows without a string ruleId are omitted.
     */
    private function ruleIdsFromJsonFindings(array $findings): array
    {
        $ruleIds = [];

        foreach ($findings as $finding) {
            if (is_string($finding['ruleId'] ?? null)) {
                $ruleIds[] = $finding['ruleId'];
            }
        }

        return $ruleIds;
    }

    /**
     * Return finding rows after asserting the report field and every row are arrays.
     *
     * @param array<string, mixed> $report - Decoded JSON report.
     *
     * @return list<array<string, mixed>> - Rows in input order with integer-keyed fields omitted; empty when findings is empty.
     */
    private function findingRows(array $report): array
    {
        $findings = $report['findings'] ?? null;
        self::assertIsArray($findings);

        $rows = [];
        foreach ($findings as $finding) {
            self::assertIsArray($finding);
            $findingRow = [];
            foreach ($finding as $key => $value) {
                if (is_string($key)) {
                    $findingRow[$key] = $value;
                }
            }

            $rows[] = $findingRow;
        }

        return $rows;
    }

    /**
     * Return the canonical summary changed-region suppression count from a decoded report.
     *
     * @param array<string, mixed> $report - Decoded JSON report.
     *
     * @return int - summary.suppressedFindings value.
     */
    private function suppressedCount(array $report): int
    {
        $summary = $report['summary'] ?? null;
        self::assertIsArray($summary);

        $suppressedCount = $summary['suppressedFindings'] ?? null;
        self::assertIsInt($suppressedCount);

        return $suppressedCount;
    }

    /**
     * Return the diff-local changed-region suppression count from a decoded report.
     *
     * @param array<string, mixed> $report - Decoded JSON report.
     *
     * @return int - diff.filteredFindings value.
     */
    private function diffSuppressedCount(array $report): int
    {
        $diff = $report['diff'] ?? null;
        self::assertIsArray($diff);

        $suppressedCount = $diff['filteredFindings'] ?? null;
        self::assertIsInt($suppressedCount);

        return $suppressedCount;
    }

    /**
     * Run gruff in a fixture project and decode its JSON report.
     *
     * @param string       $workingDirectory - Project root to run the command in.
     * @param list<string> $arguments        - CLI arguments after the PHP binary and bin path.
     *
     * @return array<string, mixed> - Decoded JSON report.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    private function runJsonAnalyse(string $workingDirectory, array $arguments): array
    {
        $process = new Process(array_merge([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php'], $arguments), $workingDirectory);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return $this->decodeJsonOutput($process);
    }

    /**
     * Build an analyse or hook process over the fixture's Example.php that reads its patch from stdin.
     *
     * @param string $workingDirectory - Project root to run the command in.
     * @param string $command          - `analyse` or `hook`.
     * @param string $patch            - Text piped to the command.
     *
     * @return Process - The unstarted process with its stdin set.
     */
    private function stdinDiffProcess(string $workingDirectory, string $command, string $patch): Process
    {
        $arguments = [PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', $command, 'Example.php', '--diff=-', '--no-config'];
        // Analyse prints text by default, and its exit must not depend on the fixture's findings.
        if ($command === 'analyse') {
            $arguments = array_merge($arguments, ['--format', 'json', '--fail-on', 'none']);
        }

        $process = new Process($arguments, $workingDirectory);
        $process->setInput($patch);

        return $process;
    }

    /**
     * Run a changed-region analyse over the fixture's Example.php and decode the report.
     *
     * @param string $workingDirectory - Project root to run the command in.
     * @param string $ranges           - Value passed to --changed-ranges.
     * @param string $scope            - Value passed to --changed-scope.
     *
     * @return array<string, mixed> - Decoded JSON report.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    private function runChangedScopeAnalyse(string $workingDirectory, string $ranges, string $scope): array
    {
        return $this->runJsonAnalyse($workingDirectory, [
            'analyse',
            'Example.php',
            '--config',
            'gruff-test.yaml',
            '--no-baseline',
            '--changed-ranges',
            $ranges,
            '--changed-scope',
            $scope,
            '--format',
            'json',
            '--fail-on',
            'none',
        ]);
    }

    /**
     * Build a minimal config selecting only the rules under test.
     *
     * @param list<string> $ruleIds - Rule ids to include.
     *
     * @return string - YAML config content.
     */
    private function ruleSelectionConfig(array $ruleIds): string
    {
        $lines = [
            'schemaVersion: gruff-php.config.v0.1',
            'selection:',
            '    rules:',
        ];

        foreach ($ruleIds as $ruleId) {
            $lines[] = '        - ' . $ruleId;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Create a size-rule fixture with only aggregate and method-size rules enabled.
     *
     * @param string $projectRoot - Temporary project root to populate.
     *
     * @return void - Writes the cumulative-size source and a config selecting the size rules under test.
     */
    private function writeSizeAggregateFixture(string $projectRoot): void
    {
        $source = file_get_contents(self::PROJECT_ROOT . '/tests/Fixtures/Size/cumulative-violations.php');
        self::assertIsString($source);

        file_put_contents($projectRoot . '/Example.php', $source);
        file_put_contents($projectRoot . '/gruff-test.yaml', <<<'YAML'
schemaVersion: gruff-php.config.v0.1
selection:
    rules:
        - size.file-length
        - size.class-length
        - size.property-count
        - size.public-method-count
        - size.method-length
        - size.parameter-count
rules:
    # An error, because a warning would repeat the class-length finding and stay silent.
    size.file-length:
        threshold: 5
        severity:  error
    size.method-length:
        threshold: 3
        severity:  warning
    size.class-length:
        threshold: 5
        severity:  warning
    size.parameter-count:
        threshold: 2
        severity:  warning
    size.public-method-count:
        threshold: 3
        severity:  warning
    size.property-count:
        threshold: 3
        severity:  warning
YAML);
    }

    /**
     * Create a file-length-only fixture for full-scan assertions.
     *
     * @param string $projectRoot - Temporary project root to populate.
     *
     * @return void - Writes Example.php and a config enabling only size.file-length with threshold 5.
     */
    private function writeFileLengthFixture(string $projectRoot): void
    {
        $source = file_get_contents(self::PROJECT_ROOT . '/tests/Fixtures/Size/cumulative-violations.php');
        self::assertIsString($source);

        file_put_contents($projectRoot . '/Example.php', $source);
        file_put_contents($projectRoot . '/gruff-test.yaml', <<<'YAML'
schemaVersion: gruff-php.config.v0.1
selection:
    rules:
        - size.file-length
rules:
    size.file-length:
        threshold: 5
        severity:  warning
YAML);
    }

    /**
     * Create a TODO-density-only fixture for aggregate anchor assertions.
     *
     * @param string $projectRoot - Temporary project root to populate.
     *
     * @return void - Writes Example.php and a config selecting only docs.todo-density.
     */
    private function writeTodoDensityFixture(string $projectRoot): void
    {
        $source = file_get_contents(self::PROJECT_ROOT . '/tests/Fixtures/Docs/todo-density.php');
        self::assertIsString($source);

        file_put_contents($projectRoot . '/Example.php', $source);
        file_put_contents($projectRoot . '/gruff-test.yaml', <<<'YAML'
schemaVersion: gruff-php.config.v0.1
selection:
    rules:
        - docs.todo-density
YAML);
    }

    /**
     * Build PHP source with one edited and one untouched method.
     *
     * @return string - PHP source with one edited and one untouched method, so diff-mode tests can target a changed region
     */
    private function changedRegionSource(): string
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
}
PHP;
    }

    /**
     * Build PHP source with two empty methods in different symbols.
     *
     * @return string - Source whose empty methods produce one finding each.
     */
    private function multiMethodIntraFileSource(): string
    {
        return <<<'PHP'
<?php
final class Example
{
    public function first(): void
    {
    }

    public function second(): void
    {
    }
}
PHP;
    }

}

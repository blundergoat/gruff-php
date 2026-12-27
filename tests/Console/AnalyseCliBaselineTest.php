<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use GruffPhp\Results\Finding\BaselineIdentity;
use JsonException;
use Symfony\Component\Process\Process;

/**
 * Covers the analyse command's trend history and baseline workflows end to end.
 *
 * Each test runs gruff-php analyse as a child process in a temporary project, e.g. with --generate-baseline or --baseline-include-absent.
 * A failure means users would see wrong baseline movement counts, resolved entries, stored trend history or exit codes.
 * Only a whole-project scan may report reviewed findings as resolved; a path-narrowed scan labels stale evaluation partial-scope.
 */
final class AnalyseCliBaselineTest extends CliTestCase
{
    /**
     * Replay a saved baseline from the parent and the source directory with an unreviewed file outside the scan.
     *
     * @return void - Checks that the CLI preserves the reviewed counts, root-relative baseline path and scan scope.
     */
    public function testLaunchDirectoryPreservesReviewedFindings(): void
    {
        $parent  = $this->tempDir();
        $project = $parent . '/sample';
        $analyse = [PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', '--format', 'json', '--fail-on', 'none', '--no-cache'];
        try {
            mkdir($project . '/src/.git', 0777, true);
            file_put_contents($project . '/composer.json', '{"name":"local/sample"}');
            file_put_contents($project . '/src/Sample.php', "<?php\nclass Sample { public function example() { return 1; } }\n");
            $generate = new Process([...$analyse, '--generate-baseline', 'reviewed.json', 'src/Sample.php'], $project);
            $generate->mustRun();
            file_put_contents($project . '/Sibling.php', "<?php\nclass Sibling {}\n");

            $launches = [
                [$parent, ['sample/reviewed.json', 'sample/src/Sample.php']],
                [$parent, ['sample/reviewed.json', '--file', 'sample/src/Sample.php']],
                [$project . '/src', ['../reviewed.json']],
            ];
            foreach ($launches as [$directory, $operands]) {
                $apply = new Process([...$analyse, '--baseline', ...$operands], $directory);
                $apply->mustRun();
                $baseline = $this->decodedJsonObjectAt($this->decodeJsonOutput($apply), 'baseline');
                self::assertSame('reviewed.json', $baseline['path'] ?? null);
                self::assertGreaterThan(0, $baseline['entries'] ?? 0);
                self::assertSame($baseline['entries'], $baseline['unchangedFindings'] ?? null);
                self::assertSame(0, $baseline['newFindings'] ?? null);

                $hook = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'hook', '--fail-on-new', '--baseline', ...$operands], $directory);
                $hook->mustRun();
                self::assertSame([], $this->decodeJsonOutput($hook)['findings']);
            }
        } finally {
            $this->removeDir($parent);
        }
    }

    /**
     * Verify analyse command writes trend history file.
     *
     * @throws JsonException - When the CLI report or stored trend history is invalid JSON.
     *
     * @return void - Asserts that analysis writes one trend entry and exposes trend metadata.
     */
    public function testAnalyseCommandWritesTrendHistoryFile(): void
    {
        $tempDir     = $this->tempDir();
        $historyPath = $tempDir . '/history/gruff-history.json';

        try {
            $process = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'tests/Fixtures/Source/Code',
                '--format',
                'json',
                '--fail-on',
                'none',
                '--history-file',
                $historyPath,
                '--no-config',
            ], __DIR__ . '/../..');
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            self::assertFileExists($historyPath);

            $report = $this->decodeJsonOutput($process);
            $this->decodedJsonObjectAt($report, 'extensions', 'php', 'topLevel', 'trend');

            $decodedHistory = json_decode((string) file_get_contents($historyPath), true, 512, JSON_THROW_ON_ERROR);

            self::assertIsArray($decodedHistory);
            self::assertCount(1, $decodedHistory);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify changed-region runs record a diff-scope trend entry without a cross-scope delta.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts separate trend scopes and no previous score or delta for the first diff run.
     */
    public function testChangedRegionTrendRecordsDiffScopeWithoutCrossScopeDelta(): void
    {
        $project = $this->createBaselineProject();

        try {
            file_put_contents($project . '/composer.json', '{}');
            $this->runInProject($project . '/src', ['analyse', 'OrderCalculator.php', '--fail-on', 'none', '--history-file', 'local.json']);
            self::assertFileExists($project . '/src/local.json');
            self::assertFileDoesNotExist($project . '/local.json');
            $fullRun    = $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none', '--no-baseline', '--history-file', 'gruff-history.json']);
            $fullReport = $this->decodeJsonOutput($fullRun);
            $fullTrend  = $this->decodedJsonObjectAt($fullReport, 'extensions', 'php', 'topLevel', 'trend');
            self::assertSame('full-project', $fullTrend['scope'] ?? null);

            $diffRun    = $this->runInProject($project, ['analyse', '--changed-ranges', '1-5', 'src/OrderCalculator.php', '--format', 'json', '--fail-on', 'none', '--no-baseline', '--history-file', 'gruff-history.json']);
            $diffReport = $this->decodeJsonOutput($diffRun);
            $diffTrend  = $this->decodedJsonObjectAt($diffReport, 'extensions', 'php', 'topLevel', 'trend');
            // The diff-scoped score joins its own series: no delta against the full-project entry.
            self::assertSame('diff', $diffTrend['scope'] ?? null);
            self::assertArrayHasKey('previousScore', $diffTrend);
            self::assertNull($diffTrend['previousScore']);
            self::assertArrayHasKey('delta', $diffTrend);
            self::assertNull($diffTrend['delta']);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify analyse command generates and applies baseline.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts explicit baseline creation and suppression of the recorded finding.
     */
    public function testAnalyseCommandGeneratesAndAppliesBaseline(): void
    {
        $tempDir      = $this->tempDir();
        $baselinePath = $tempDir . '/gruff-baseline.json';

        try {
            $generateProcess = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'tests/Fixtures/Source/Code',
                '--format',
                'json',
                '--fail-on',
                'none',
                '--generate-baseline',
                $baselinePath,
                '--no-config',
            ], __DIR__ . '/../..');
            $generateProcess->run();

            self::assertSame(0, $generateProcess->getExitCode(), $generateProcess->getErrorOutput());
            self::assertFileExists($baselinePath);

            $generatedReport   = $this->decodeJsonOutput($generateProcess);
            $generatedBaseline = $generatedReport['baseline'] ?? null;
            self::assertIsArray($generatedBaseline);
            self::assertSame(true, $generatedBaseline['generated'] ?? null);
            self::assertSame(1, $generatedBaseline['entries'] ?? null);

            $applyProcess = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'tests/Fixtures/Source/Code',
                '--format',
                'json',
                '--fail-on',
                'none',
                '--baseline',
                $baselinePath,
                '--no-config',
            ], __DIR__ . '/../..');
            $applyProcess->run();

            self::assertSame(0, $applyProcess->getExitCode(), $applyProcess->getErrorOutput());
            $appliedReport   = $this->decodeJsonOutput($applyProcess);
            $appliedBaseline = $appliedReport['baseline'] ?? null;
            $summary         = $appliedReport['summary'] ?? null;
            self::assertIsArray($appliedBaseline);
            self::assertIsArray($summary);
            self::assertSame(1, $appliedBaseline['suppressedFindings'] ?? null);
            $findingCounts = $summary['findings'] ?? null;
            self::assertIsArray($findingCounts);
            self::assertSame(0, $findingCounts['total'] ?? null);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify analyse rejects a baseline with an invalid schema version.
     *
     * @return void - Asserts a baseline-schema diagnostic and usage-error exit.
     */
    public function testAnalyseCommandRejectsInvalidBaselineJson(): void
    {
        $tempDir      = $this->tempDir();
        $baselinePath = $tempDir . '/broken-baseline.json';

        try {
            file_put_contents($baselinePath, '{"schemaVersion":"wrong","findings":[]}');

            $process = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'tests/Fixtures/Source/Code',
                '--fail-on',
                'none',
                '--baseline',
                $baselinePath,
            ], __DIR__ . '/../..');
            $process->run();

            self::assertSame(2, $process->getExitCode());
            self::assertStringContainsString('[BASELINE-ERROR]', $process->getOutput());
            self::assertStringContainsString('Baseline schemaVersion must be "gruff.baseline.v3".', $process->getOutput());
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify a legacy v1 baseline fails closed with a regenerate instruction instead of parsing silently.
     *
     * @return void - Asserts refusal of a v1 baseline and advice to regenerate it.
     */
    public function testAnalyseCommandFailsClosedOnLegacyV1Baseline(): void
    {
        $tempDir      = $this->tempDir();
        $baselinePath = $tempDir . '/gruff-baseline.json';

        try {
            file_put_contents(
                $baselinePath,
                '{"schemaVersion":"gruff.baseline.v1","findings":[{"fingerprint":"0123456789abcdef","ruleId":"docs.example","file":"src/Example.php","line":1,"symbol":null,"message":"Example finding."}]}',
            );

            $process = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'tests/Fixtures/Source/Code',
                '--fail-on',
                'none',
                '--baseline',
                $baselinePath,
            ], __DIR__ . '/../..');
            $process->run();

            self::assertSame(2, $process->getExitCode());
            self::assertStringContainsString('[BASELINE-ERROR]', $process->getOutput());
            self::assertStringContainsString('Baseline schema "gruff.baseline.v1" is no longer supported', $process->getOutput());
            self::assertStringContainsString('--generate-baseline', $process->getOutput());
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify every command a v1-baseline refusal prints actually works against a v1 file at the default filename, so
     * no refusal sends the user to another refusal.
     *
     * @return void - Asserts that every suggested recovery command succeeds against the rejected v1 file.
     */
    public function testEveryCommandAV1RefusalPrintsWorks(): void
    {
        $project = $this->tempDir();

        try {
            mkdir($project . '/src');
            file_put_contents($project . '/src/Example.php', "<?php\n\ndeclare(strict_types=1);\n\necho 'example';\n");
            $v1Baseline = '{"schemaVersion":"gruff.baseline.v1","findings":[]}';
            file_put_contents($project . '/gruff-baseline.json', $v1Baseline);

            // Each tested v1-baseline route and the refusal it meets first.
            $refusals = [
                ['analyse', 'src', '--baseline', 'gruff-baseline.json'],
                ['analyse', 'src', '--migrate-baseline', 'gruff-baseline.json', '--generate-baseline', 'migrated.json'],
                ['analyse', 'src', '--generate-baseline', 'gruff-baseline.json'],
            ];
            $advisedCommands = [];

            foreach ($refusals as $refusalArgs) {
                $refusal = new Process(array_merge([PHP_BINARY, __DIR__ . '/../../bin/gruff-php'], $refusalArgs), $project);
                $refusal->run();
                $refusalText = $refusal->getOutput() . $refusal->getErrorOutput();

                self::assertSame(2, $refusal->getExitCode(), $refusalText);
                self::assertStringNotContainsString('--migrate-baseline gruff-baseline.json', $refusalText, 'A v1 file cannot be migrated.');

                // Extract every backticked gruff-php command so the test can verify the printed recovery advice.
                preg_match_all('/`gruff-php ([^`]+)`/', $refusalText, $matches);
                $advisedCommands = [...$advisedCommands, ...$matches[1]];
            }

            self::assertNotSame([], $advisedCommands);
            // The regenerate-in-place route must be printed as a command too, or this test would never run it.
            self::assertNotSame([], array_filter($advisedCommands, static fn(string $command): bool => str_contains($command, '--force')));

            foreach (array_unique($advisedCommands) as $advisedCommand) {
                file_put_contents($project . '/gruff-baseline.json', $v1Baseline);
                $arguments = explode(' ', str_replace('<new path>', 'regenerated.json', $advisedCommand));
                $followed  = new Process(array_merge([PHP_BINARY, __DIR__ . '/../../bin/gruff-php'], $arguments, ['--fail-on', 'none']), $project);
                $followed->run();

                self::assertSame(0, $followed->getExitCode(), $advisedCommand . "\n" . $followed->getOutput() . $followed->getErrorOutput());
            }
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify analyse command writes and auto applies default baseline file.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts default-path baseline generation and automatic suppression on the next run.
     */
    public function testAnalyseCommandWritesAndAutoAppliesDefaultBaselineFile(): void
    {
        $project = $this->createBaselineProject();

        try {
            $generateProcess = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'src',
                '--format',
                'json',
                '--fail-on',
                'none',
                '--generate-baseline',
            ], $project);
            $generateProcess->run();

            self::assertSame(0, $generateProcess->getExitCode(), $generateProcess->getErrorOutput());
            self::assertFileExists($project . '/gruff-baseline.json');

            $generatedReport   = $this->decodeJsonOutput($generateProcess);
            $generatedBaseline = $generatedReport['baseline'] ?? null;
            self::assertIsArray($generatedBaseline);
            self::assertSame('gruff-baseline.json', $generatedBaseline['path'] ?? null);
            self::assertSame(true, $generatedBaseline['generated'] ?? null);
            self::assertSame(1, $generatedBaseline['entries'] ?? null);
            self::assertSame('default', $generatedBaseline['source'] ?? null);

            $autoApplyProcess = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'src',
                '--format',
                'json',
                '--fail-on',
                'none',
            ], $project);
            $autoApplyProcess->run();

            self::assertSame(0, $autoApplyProcess->getExitCode(), $autoApplyProcess->getErrorOutput());
            $autoReport   = $this->decodeJsonOutput($autoApplyProcess);
            $autoBaseline = $autoReport['baseline'] ?? null;
            self::assertIsArray($autoBaseline);
            self::assertSame('gruff-baseline.json', $autoBaseline['path'] ?? null);
            self::assertSame(false, $autoBaseline['generated'] ?? null);
            self::assertSame(1, $autoBaseline['suppressedFindings'] ?? null);
            self::assertSame('default', $autoBaseline['source'] ?? null);
            $autoSummary = $autoReport['summary'] ?? null;
            self::assertIsArray($autoSummary);
            $autoCounts = $autoSummary['findings'] ?? null;
            self::assertIsArray($autoCounts);
            self::assertSame(0, $autoCounts['total'] ?? null);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify analyse command skips auto baseline with no baseline flag.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts that disabling the default baseline exposes the finding and omits baseline metadata.
     */
    public function testAnalyseCommandSkipsAutoBaselineWithNoBaselineFlag(): void
    {
        $project = $this->createBaselineProject();

        try {
            $generateProcess = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'src',
                '--format',
                'json',
                '--fail-on',
                'none',
                '--generate-baseline',
            ], $project);
            $generateProcess->run();
            self::assertSame(0, $generateProcess->getExitCode(), $generateProcess->getErrorOutput());

            $skippedProcess = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'src',
                '--format',
                'json',
                '--fail-on',
                'none',
                '--no-baseline',
            ], $project);
            $skippedProcess->run();

            self::assertSame(0, $skippedProcess->getExitCode(), $skippedProcess->getErrorOutput());
            $report = $this->decodeJsonOutput($skippedProcess);
            self::assertArrayNotHasKey('baseline', $report);
            $skippedSummary = $report['summary'] ?? null;
            self::assertIsArray($skippedSummary);
            $skippedCounts = $skippedSummary['findings'] ?? null;
            self::assertIsArray($skippedCounts);
            self::assertGreaterThan(0, $skippedCounts['total'] ?? 0);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify analyse command shows new findings after baseline generation.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts suppression of recorded debt while findings in a new file remain visible.
     */
    public function testAnalyseCommandShowsNewFindingsAfterBaselineGeneration(): void
    {
        $project = $this->createBaselineProject();

        try {
            $generateProcess = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'src',
                '--format',
                'json',
                '--fail-on',
                'none',
                '--generate-baseline',
            ], $project);
            $generateProcess->run();
            self::assertSame(0, $generateProcess->getExitCode(), $generateProcess->getErrorOutput());

            file_put_contents(
                $project . '/src/Newcomer.php',
                "<?php\n\ndeclare(strict_types=1);\n\nfinal readonly class Newcomer\n{\n    public function arrive(int \$x): int\n    {\n        return \$x;\n    }\n}\n",
            );

            $rerunProcess = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'src',
                '--format',
                'json',
                '--fail-on',
                'none',
            ], $project);
            $rerunProcess->run();

            self::assertSame(0, $rerunProcess->getExitCode(), $rerunProcess->getErrorOutput());
            $report   = $this->decodeJsonOutput($rerunProcess);
            $baseline = $report['baseline'] ?? null;
            self::assertIsArray($baseline);
            self::assertSame(1, $baseline['suppressedFindings'] ?? null);

            $findings = $report['findings'] ?? null;
            self::assertIsArray($findings);
            $newFiles = array_values(array_filter(
                $findings,
                static fn (mixed $finding): bool => is_array($finding)
                    && ($finding['file'] ?? null) === 'src/Newcomer.php',
            ));
            self::assertNotSame([], $newFiles, 'A new finding introduced after baseline generation must still be reported.');
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify analyse command reports stale baseline entries.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts that fixing the recorded finding marks one baseline entry stale.
     */
    public function testAnalyseCommandReportsStaleBaselineEntries(): void
    {
        $project = $this->createBaselineProject();

        try {
            $generateProcess = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'src',
                '--format',
                'json',
                '--fail-on',
                'none',
                '--generate-baseline',
            ], $project);
            $generateProcess->run();
            self::assertSame(0, $generateProcess->getExitCode(), $generateProcess->getErrorOutput());

            file_put_contents(
                $project . '/src/OrderCalculator.php',
                "<?php\n\ndeclare(strict_types=1);\n\nnamespace Fixtures\\Source\\Code;\n\n/**\n * Documents the public surface so the docs.missing-phpdoc finding goes away.\n */\nfinal readonly class OrderCalculator\n{\n    /**\n     * Sum the subtotal and tax to produce the order total.\n     */\n    public function calculateTotal(int \$subtotal, int \$taxAmount): int\n    {\n        return \$subtotal + \$taxAmount;\n    }\n}\n",
            );

            // Only a whole-project scan may count a missing reviewed finding as resolved, so the rerun scans the project root.
            $rerunProcess = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                '.',
                '--format',
                'json',
                '--fail-on',
                'none',
            ], $project);
            $rerunProcess->run();

            self::assertSame(0, $rerunProcess->getExitCode(), $rerunProcess->getErrorOutput());
            $report   = $this->decodeJsonOutput($rerunProcess);
            $baseline = $report['baseline'] ?? null;
            self::assertIsArray($baseline);
            self::assertSame('full-project', $baseline['staleEvaluation'] ?? null);
            self::assertSame(1, $baseline['staleEntries'] ?? null);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify analyse command rejects no baseline combined with baseline.
     *
     * @return void - Asserts rejection of conflicting baseline-selection flags.
     */
    public function testAnalyseCommandRejectsNoBaselineCombinedWithBaseline(): void
    {
        $project = $this->createBaselineProject();

        try {
            $process = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'src',
                '--format',
                'text',
                '--fail-on',
                'none',
                '--no-baseline',
                '--baseline=gruff-baseline.json',
            ], $project);
            $process->run();

            self::assertSame(2, $process->getExitCode());
            self::assertStringContainsString('--no-baseline cannot be combined with --baseline.', $process->getOutput());
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify analyse command rejects baseline combined with generate baseline.
     *
     * @return void - Asserts rejection of simultaneous baseline loading and generation.
     */
    public function testAnalyseCommandRejectsBaselineCombinedWithGenerateBaseline(): void
    {
        $project = $this->createBaselineProject();

        try {
            $process = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'src',
                '--format',
                'text',
                '--fail-on',
                'none',
                '--baseline=gruff-baseline.json',
                '--generate-baseline',
            ], $project);
            $process->run();

            self::assertSame(2, $process->getExitCode());
            self::assertStringContainsString('--baseline and --generate-baseline are mutually exclusive.', $process->getOutput());
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify resolving a baselined finding reports it as a resolved bucket and lists it only with the flag.
     *
     * @return void - Asserts resolved counts and opt-in resolved-entry details in text and Markdown.
     */
    public function testBaselineIncludeAbsentListsResolvedEntries(): void
    {
        $project = $this->createBaselineProject();

        try {
            $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none', '--generate-baseline']);

            // Fully document the public surface and comment the return so every baselined finding resolves with nothing new.
            file_put_contents(
                $project . '/src/OrderCalculator.php',
                "<?php\n\ndeclare(strict_types=1);\n\nnamespace Fixtures\\Source\\Code;\n\n/**\n * Calculates order totals for baseline movement tests.\n */\nfinal readonly class OrderCalculator\n{\n    /**\n     * Sum the subtotal and tax to produce the order total.\n     *\n     * @param int \$subtotal  Order subtotal in minor units.\n     * @param int \$taxAmount Tax to add in minor units.\n     * @return int Combined order total.\n     */\n    public function calculateTotal(int \$subtotal, int \$taxAmount): int\n    {\n        // Order total is the subtotal plus tax, both already in minor units.\n        return \$subtotal + \$taxAmount;\n    }\n}\n",
            );

            // Only a whole-project scan may count a missing reviewed finding as resolved, so each rerun scans the project root.
            $defaultRun = $this->runInProject($project, ['analyse', '.', '--format', 'text', '--fail-on', 'none']);
            self::assertStringContainsString('Movement: 0 new, 0 unchanged, 1 resolved', $defaultRun->getOutput());
            self::assertStringNotContainsString('Resolved entries:', $defaultRun->getOutput());

            $textRun = $this->runInProject($project, ['analyse', '.', '--format', 'text', '--fail-on', 'none', '--baseline-include-absent']);
            self::assertStringContainsString('Resolved entries:', $textRun->getOutput());
            self::assertStringContainsString('docs.missing-phpdoc', $textRun->getOutput());

            $markdownRun = $this->runInProject($project, ['analyse', '.', '--format', 'markdown', '--fail-on', 'none', '--baseline-include-absent']);
            self::assertStringContainsString('**Baseline:** 0 new, 0 unchanged, 1 resolved', $markdownRun->getOutput());
            self::assertStringContainsString('<details><summary>Resolved baseline entries</summary>', $markdownRun->getOutput());
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify a new finding and a still-matching finding land in the new and unchanged buckets.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts that existing debt stays unchanged and an added file creates new findings.
     */
    public function testBaselineMovementCountsNewAndUnchanged(): void
    {
        $project = $this->createBaselineProject();

        try {
            $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none', '--generate-baseline']);

            file_put_contents(
                $project . '/src/Newcomer.php',
                "<?php\n\ndeclare(strict_types=1);\n\n/**\n * Newcomer fixture introduced after baseline generation.\n */\nfinal readonly class Newcomer\n{\n    public function arrive(int \$amount): int\n    {\n        return \$amount;\n    }\n}\n",
            );

            $jsonRun  = $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none']);
            $report   = $this->decodeJsonOutput($jsonRun);
            $baseline = $this->decodedJsonObjectAt($report, 'baseline');
            $buckets  = $this->decodedJsonObjectAt($baseline, 'extensions', 'php', 'baseline', 'buckets');
            self::assertSame(1, $buckets['unchanged'] ?? null);
            self::assertSame(0, $buckets['absent'] ?? null);
            self::assertGreaterThanOrEqual(1, $buckets['new'] ?? 0);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify a line inserted above a baselined finding leaves the accepted debt suppressed.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts that a source-line shift preserves baseline suppression and movement counts.
     */
    public function testLineShiftAboveBaselinedFindingKeepsItSuppressed(): void
    {
        $project = $this->createBaselineProject();

        try {
            $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none', '--generate-baseline']);

            // Insert one line above the baselined finding so its line, endLine, and fingerprint all shift.
            $fixture = (string)file_get_contents($project . '/src/OrderCalculator.php');
            file_put_contents(
                $project . '/src/OrderCalculator.php',
                str_replace(
                    'declare(strict_types=1);',
                    "declare(strict_types=1);\n\n// Unrelated line inserted above the accepted finding.",
                    $fixture,
                ),
            );

            $rerun    = $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none']);
            $report   = $this->decodeJsonOutput($rerun);
            $baseline = $this->decodedJsonObjectAt($report, 'baseline');
            $buckets  = $this->decodedJsonObjectAt($baseline, 'extensions', 'php', 'baseline', 'buckets');
            self::assertSame(0, $buckets['new'] ?? null);
            self::assertSame(1, $buckets['unchanged'] ?? null);
            self::assertSame(0, $buckets['absent'] ?? null);
            $summary = $report['summary'] ?? null;
            self::assertIsArray($summary);
            $counts = $summary['findings'] ?? null;
            self::assertIsArray($counts);
            self::assertSame(0, $counts['total'] ?? null);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify a review stays on its @var assertion when an earlier assertion of the same variable starts warning.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts that the earlier newly bare annotation is new while the later review stays bound.
     */
    public function testEarlierVarAssertionThatStartsWarningDoesNotInheritTheReview(): void
    {
        $project = $this->tempDir();
        self::assertTrue(mkdir($project . '/src', 0777, true));
        file_put_contents($project . '/README.md', "Baseline ordinal fixture.\n");
        $source = <<<'PHP'
            <?php

            declare(strict_types=1);

            /**
             * Two @var assertions of one variable.
             */
            final class Pair
            {
                /**
                 * Reads two values.
                 *
                 * @param array<string, int> $input - raw input
                 *
                 * @return int - the sum
                 */
                public function read(array $input): int
                {
                    /** @var int $value the caller validated this key */
                    $value = $input['a'];
                    $total = $value;
                    /** @var int $value */
                    $value = $input['b'];

                    return $total + $value;
                }
            }

            PHP;
        file_put_contents($project . '/src/Pair.php', $source);

        try {
            // Only the second assertion lacks a description, so it is the one the user reviews.
            $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none', '--no-config', '--generate-baseline']);

            // Dropping the first assertion's description makes it warn for the first time.
            file_put_contents($project . '/src/Pair.php', str_replace(' the caller validated this key', '', $source));

            $report   = $this->decodeJsonOutput($this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none', '--no-config']));
            $buckets  = $this->decodedJsonObjectAt($report, 'baseline', 'extensions', 'php', 'baseline', 'buckets');
            $findings = $report['findings'] ?? null;
            self::assertIsArray($findings);
            self::assertCount(1, $findings);
            $finding = $this->decodedJsonObject($findings[0] ?? null);
            self::assertSame('docs.var-annotation-description', $finding['ruleId'] ?? null);
            self::assertSame(19, $finding['line'] ?? null);
            self::assertSame(1, $buckets['new'] ?? null);
            self::assertSame(0, $buckets['absent'] ?? null);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify a gate on new warnings trips on instances beyond a group's accepted count and passes within it.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts a failing gate above the accepted count and zero new findings within it.
     */
    public function testNewFindingsGateTripsOnGroupCountOverflow(): void
    {
        $project = $this->createBaselineProject();

        try {
            // Two anonymous classes sharing an undocumented method name emit two findings
            // with identical (file, ruleId, message) identity, so they land in one baseline group.
            file_put_contents(
                $project . '/src/Handlers.php',
                "<?php\n\n\$first = new class {\n    public function handle(): int\n    {\n        return 1;\n    }\n};\n\n\$second = new class {\n    public function handle(): int\n    {\n        return 2;\n    }\n};\n",
            );
            file_put_contents(
                $project . '/gate.yaml',
                "schemaVersion: gruff-php.config.v0.1\nfailureConditions:\n  newFindings:\n    severityThresholds:\n      warning: 0\n",
            );
            $this->writeHandlerGroupBaseline($project, 1);

            $overflowRun = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'src/Handlers.php',
                '--format',
                'json',
                '--config',
                'gate.yaml',
                '--baseline',
                'gruff-baseline.json',
                '--include-rule',
                'docs.missing-phpdoc',
            ], $project);
            $overflowRun->run();

            self::assertSame(1, $overflowRun->getExitCode(), $overflowRun->getErrorOutput());
            $overflowReport   = $this->decodeJsonOutput($overflowRun);
            $overflowBaseline = $this->decodedJsonObjectAt($overflowReport, 'baseline');
            self::assertSame(1, $overflowBaseline['newFindings'] ?? null);

            // Accepting both instances in the group must clear the gate.
            $this->writeHandlerGroupBaseline($project, 2);
            $withinBudgetRun = $this->runInProject($project, [
                'analyse',
                'src/Handlers.php',
                '--format',
                'json',
                '--config',
                'gate.yaml',
                '--baseline',
                'gruff-baseline.json',
                '--include-rule',
                'docs.missing-phpdoc',
            ]);
            $withinBudgetReport   = $this->decodeJsonOutput($withinBudgetRun);
            $withinBudgetBaseline = $this->decodedJsonObjectAt($withinBudgetReport, 'baseline');
            self::assertSame(0, $withinBudgetBaseline['newFindings'] ?? null);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Write a one-row v3 baseline for the shared anonymous-class handler identity used by the count-overflow test.
     *
     * @param string $project       - Fixture project root the baseline is written into.
     * @param int    $acceptedCount - Reviewed occurrence count for the shared identity.
     *
     * @return void - Writes the requested accepted count for the shared handler identity.
     */
    private function writeHandlerGroupBaseline(string $project, int $acceptedCount): void
    {
        $identity = BaselineIdentity::computeFor('php', 'docs.missing-phpdoc', 'src/Handlers.php', 'class@anonymous::handle()#1');

        file_put_contents(
            $project . '/gruff-baseline.json',
            sprintf(
                '{"schemaVersion":"gruff.baseline.v3","toolLanguage":"php","generatedAt":"2026-09-05T00:00:00+00:00","occurrences":[{"identity":"%s","count":%d}],"sensitive":{"eligible":false,"reason":"r","counts":{"total":0,"byRule":{}}}}',
                $identity,
                $acceptedCount,
            ),
        );
    }

    /**
     * Verify changed-only runs do not mark unscanned baseline entries absent.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts that a diff run reports new findings without marking unscanned debt absent.
     */
    public function testChangedOnlyBaselineDoesNotMarkUnscannedEntriesAbsent(): void
    {
        $project = $this->createBaselineProject();

        try {
            file_put_contents(
                $project . '/src/Changed.php',
                "<?php\n\ndeclare(strict_types=1);\n\n/**\n * Clean file used for changed-only baseline scope.\n */\nfinal readonly class Changed\n{\n    /**\n     * Return the input amount.\n     *\n     * @param int \$amount Input amount.\n     * @return int Same amount.\n     */\n    public function amount(int \$amount): int\n    {\n        return \$amount;\n    }\n}\n",
            );
            $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none', '--generate-baseline']);
            $this->gitInProject($project, ['init', '-q']);
            $this->gitInProject($project, ['add', 'README.md', 'src/OrderCalculator.php', 'src/Changed.php', 'gruff-baseline.json']);
            $this->gitInProject($project, ['-c', 'user.email=t@t', '-c', 'user.name=t', 'commit', '-qm', 'base']);

            file_put_contents(
                $project . '/src/Changed.php',
                "<?php\n\ndeclare(strict_types=1);\n\n/**\n * File changed after baseline generation.\n */\nfinal readonly class Changed\n{\n    public function amount(int \$amount): int\n    {\n        return \$amount;\n    }\n}\n",
            );

            $jsonRun  = $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none', '--diff-vs', 'HEAD', '--changed-only']);
            $report   = $this->decodeJsonOutput($jsonRun);
            $baseline = $this->decodedJsonObjectAt($report, 'baseline');
            self::assertSame('not-evaluated-diff-scope', $baseline['staleEvaluation'] ?? null);
            $buckets = $this->decodedJsonObjectAt($baseline, 'extensions', 'php', 'baseline', 'buckets');
            self::assertSame(0, $buckets['absent'] ?? null);
            self::assertGreaterThanOrEqual(1, $buckets['new'] ?? 0);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify a scan of part of the project leaves reviewed findings in unscanned files unresolved.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts the partial-scope label, no resolved entries, and the scanned file's findings still suppressed.
     */
    public function testPathNarrowedScanDoesNotMarkUnscannedEntriesResolved(): void
    {
        $project = $this->createTwoFolderBaselineProject();

        try {
            $partialRun = $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none']);
            $baseline   = $this->decodedJsonObjectAt($this->decodeJsonOutput($partialRun), 'baseline');

            // lib/ was never read, so its reviewed findings are unknown rather than resolved.
            self::assertSame('partial-scope', $baseline['staleEvaluation'] ?? null);
            self::assertSame(0, $baseline['staleEntries'] ?? null);
            self::assertGreaterThan(0, $baseline['suppressedFindings'] ?? 0);

            // Asking for the root still leaves reviewed code unevaluated when parsing is skipped or fails.
            $bounded = $this->runInProject($project, ['analyse', '.', '--format', 'json', '--fail-on', 'none', '--deep-scan-budget', '1:1']);
            $limited = $this->decodedJsonObjectAt($this->decodeJsonOutput($bounded), 'baseline');
            self::assertSame('partial-scope', $limited['staleEvaluation'] ?? null);
            self::assertSame(0, $limited['staleEntries'] ?? null);

            file_put_contents($project . '/lib/OrderCalculator.php', "<?php\nfunction (");
            $broken = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', '.', '--format', 'json', '--fail-on', 'none'], $project);
            $broken->run();
            self::assertSame(2, $broken->getExitCode());
            $incomplete = $this->decodedJsonObjectAt($this->decodeJsonOutput($broken), 'baseline');
            self::assertSame('partial-scope', $incomplete['staleEvaluation'] ?? null);
            self::assertSame(0, $incomplete['staleEntries'] ?? null);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify a scan named by `./` counts as the whole project and still reports removed reviewed findings as resolved.
     *
     * @throws JsonException - When the CLI report cannot be decoded as JSON.
     *
     * @return void - Asserts the full-project label and resolved entries for the deleted file's findings.
     */
    public function testRootSpellingScanStillMarksRemovedEntriesResolved(): void
    {
        $project = $this->createTwoFolderBaselineProject();

        try {
            self::assertTrue(unlink($project . '/lib/OrderCalculator.php'));
            $fullRun  = $this->runInProject($project, ['analyse', './', '--format', 'json', '--fail-on', 'none']);
            $baseline = $this->decodedJsonObjectAt($this->decodeJsonOutput($fullRun), 'baseline');

            self::assertSame('full-project', $baseline['staleEvaluation'] ?? null);
            self::assertGreaterThan(0, $baseline['staleEntries'] ?? 0);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Build the baseline fixture project with the same reviewed file in src/ and lib/, and a baseline from a whole-project scan.
     *
     * @return string - Project directory holding both copies and gruff-baseline.json.
     */
    private function createTwoFolderBaselineProject(): string
    {
        $project = $this->createBaselineProject();
        self::assertTrue(mkdir($project . '/lib'));
        self::assertTrue(copy($project . '/src/OrderCalculator.php', $project . '/lib/OrderCalculator.php'));
        $this->runInProject($project, ['analyse', '--format', 'json', '--fail-on', 'none', '--generate-baseline']);

        return $project;
    }

    /**
     * Verify a run limited to changed code cannot save a baseline, even with --force, because it would drop every other review.
     *
     * @return void - Asserts exit code 2, the reason, and an unchanged baseline file for each option.
     */
    public function testChangedLineRunCannotReplaceABaseline(): void
    {
        $project = $this->createBaselineProject();

        try {
            $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none', '--generate-baseline']);
            $reviewed = file_get_contents($project . '/gruff-baseline.json');

            // An empty patch, a Git reference, explicit lines and a comparison of changed files all select only part of the project.
            foreach ([['--diff', '-'], ['--since', 'HEAD'], ['--changed-ranges', '1-1'], ['--diff-base', 'HEAD', '--changed-only']] as $selector) {
                $refused = new Process(
                    [PHP_BINARY, __DIR__ . '/../../bin/gruff-php', 'analyse', 'src', ...$selector, '--generate-baseline', 'gruff-baseline.json', '--force'],
                    $project,
                );
                $refused->run();

                self::assertSame(2, $refused->getExitCode(), $refused->getOutput() . $refused->getErrorOutput());
                self::assertStringContainsString('--generate-baseline cannot be combined with --diff', $refused->getOutput() . $refused->getErrorOutput());
                self::assertSame($reviewed, file_get_contents($project . '/gruff-baseline.json'));
            }
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify a fatal scan diagnostic prevents --generate-baseline from overwriting an existing baseline with empty data.
     *
     * @return void - Asserts exit code 2 and byte-identical preservation of the existing baseline file.
     */
    public function testFatalDiagnosticPreservesExistingBaselineOnGenerate(): void
    {
        $project = $this->createBaselineProject();

        try {
            $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--fail-on', 'none', '--generate-baseline', 'reviewed.json']);
            $originalBytes = file_get_contents($project . '/reviewed.json');
            self::assertIsString($originalBytes);
            self::assertNotFalse(file_put_contents($project . '/src/Broken.php', "<?php\nfunction ( {\n"));

            $failed = new Process([
                PHP_BINARY,
                __DIR__ . '/../../bin/gruff-php',
                'analyse',
                'src',
                '--generate-baseline',
                'reviewed.json',
                '--format',
                'json',
                '--fail-on',
                'none',
            ], $project);
            $failed->run();

            self::assertSame(2, $failed->getExitCode(), $failed->getOutput() . $failed->getErrorOutput());
            self::assertSame($originalBytes, file_get_contents($project . '/reviewed.json'));
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Run the analyse CLI inside a project directory and return the finished process.
     *
     * @param string       $project - Working directory the binary runs in, so relative paths resolve against it.
     * @param list<string> $args    - CLI arguments passed after the binary; command failures fail the test.
     *
     * @return Process - Completed CLI process after its successful exit has been asserted.
     */
    private function runInProject(string $project, array $args): Process
    {
        $process = new Process(array_merge([PHP_BINARY, __DIR__ . '/../../bin/gruff-php'], $args), $project);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return $process;
    }

    /**
     * Run git inside a fixture project.
     *
     * @param string       $project - Fixture repository root.
     * @param list<string> $args    - Git arguments executed in the fixture repository.
     *
     * @return void - Asserts that the fixture Git command completes successfully.
     */
    private function gitInProject(string $project, array $args): void
    {
        $process = new Process(array_merge(['git'], $args), $project);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }
}

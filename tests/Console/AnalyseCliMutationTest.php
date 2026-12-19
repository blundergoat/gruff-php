<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use GruffPhp\Cli\Command\AnalyseCommandSetupBuilder;
use JsonException;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

/**
 * Covers analyse output when an Infection report is supplied.
 * Checks mutation totals, finding metadata, and text and Markdown summaries.
 * Checks budget and baseline findings with --fail-on=none and a successful exit.
 */
final class AnalyseCliMutationTest extends CliTestCase
{
    /**
     * A missing pipe function can fail after Infection has already started. The marker catches even one unexpected launch.
     *
     * @param string $function - PHP function disabled for this analysis.
     *
     * @return void - Checks that the old report contributes no results and that Infection never starts.
     * @throws JsonException - If the analysis report cannot be decoded.
     */
    #[TestWith(['proc_open'])]
    #[TestWith(['proc_get_status'])]
    #[TestWith(['proc_close'])]
    #[TestWith(['stream_select'])]
    #[TestWith(['stream_set_blocking'])]
    public function testRestrictedPhpRejectsInfectionBeforeLaunch(string $function): void
    {
        $project = $this->createBaselineProject();
        try {
            file_put_contents($project . '/infection', "#!/bin/sh\necho started > launched\n");
            self::assertTrue(chmod($project . '/infection', 0755));
            self::assertTrue(copy(self::PROJECT_ROOT . '/tests/Fixtures/Mutation/Infection/infection-valid.json', $project . '/old.json'));
            $process = new Process([
                PHP_BINARY, '-d', 'disable_functions=' . $function, self::PROJECT_ROOT . '/bin/gruff-php',
                'analyse', 'src', '--format=json', '--no-config', '--no-cache',
                '--infection-run', '--infection-bin=./infection', '--infection-report=old.json',
            ], $project);
            $process->run();

            self::assertSame(2, $process->getExitCode(), $process->getErrorOutput());
            $report = $this->decodeJsonOutput($process);
            self::assertIsArray($report['diagnostics']);
            self::assertSame(['mutation-tool-error'], array_column($report['diagnostics'], 'type'));
            self::assertSame(0, $this->decodedJsonObjectAt($report, 'summary')['discoveredFiles']);
            self::assertStringContainsString($function, $process->getOutput());
            self::assertStringNotContainsString('mutation.survived-mutant', $process->getOutput());
            self::assertFileDoesNotExist($project . '/launched');
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Keeps a launch project's policy for nested packages and refuses executable discovery in an external package.
     *
     * @return void - Verifies both selected roots and the external mutation run's usage diagnostic.
     */
    public function testNestedAndExternalPackageAuthority(): void
    {
        $workspace = $this->tempDir();
        $project = $workspace . '/outer';
        $package = $project . '/child';
        self::assertTrue(mkdir($package, 0777, true));

        try {
            file_put_contents($project . '/composer.json', '{}');
            file_put_contents($package . '/composer.json', '{}');
            file_put_contents($package . '/unit.php', "<?php\necho 1;\n");
            self::assertSame($project, AnalyseCommandSetupBuilder::projectRootFromTargets($project, ['child/unit.php']));
            self::assertSame($package, AnalyseCommandSetupBuilder::projectRootFromTargets($package, ['unit.php']));
            $run = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', 'outer/child',
                '--no-config', '--no-cache', '--format', 'json', '--infection-run', '--infection-bin', './absent',
                '--infection-report', 'mutation.json'], $workspace);
            $run->run();
            self::assertSame(2, $run->getExitCode());
            self::assertStringContainsString('Start Infection from the selected project', $run->getOutput());

            self::assertTrue(mkdir($package . '/src'));
            $nested = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', '.',
                '--no-config', '--no-cache', '--format', 'json', '--infection-run', '--infection-bin', './absent',
                '--infection-report', 'mutation.json'], $package . '/src');
            $nested->run();
            self::assertSame(2, $nested->getExitCode());
            self::assertStringContainsString('Start Infection from the selected project', $nested->getOutput());
        } finally {
            $this->removeDir($workspace);
        }
    }

    /**
     * Verify analyse command ingests infection report in JSON.
     *
     * @throws JsonException - If decoding the command's JSON output fails.
     *
     * @return void - Asserts mutation totals and MSI and covered MSI metadata on the first survived-mutant finding.
     */
    public function testAnalyseCommandIngestsInfectionReportInJson(): void
    {
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/../../bin/gruff-php',
            'analyse',
            'tests/Fixtures/Source/Code',
            '--infection-report',
            'tests/Fixtures/Mutation/Infection/infection-valid.json',
            '--format',
            'json',
            '--fail-on',
            'none',
            '--no-config',
        ], __DIR__ . '/../..');
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        $report   = $this->decodeJsonOutput($process);
        $mutation = $this->decodedJsonObjectAt($report, 'extensions', 'php', 'topLevel', 'mutation');
        $findings = $report['findings'] ?? null;

        $totals = $mutation['totals'] ?? null;
        self::assertIsArray($totals);
        self::assertEquals(50.0, $totals['msi'] ?? null);
        self::assertSame(2, $totals['survivedMutants'] ?? null);
        self::assertIsArray($findings);
        self::assertContains(
            'mutation.survived-mutant',
            array_map(
                static fn (mixed $finding): mixed => is_array($finding) ? ($finding['ruleId'] ?? null) : null,
                $findings,
            ),
        );

        $mutationFindings = array_values(array_filter(
            $findings,
            static fn (mixed $finding): bool => is_array($finding)
                && ($finding['ruleId'] ?? null) === 'mutation.survived-mutant',
        ));
        $firstMutationFinding = $mutationFindings[0] ?? null;

        self::assertIsArray($firstMutationFinding);
        $metadata = $firstMutationFinding['metadata'] ?? null;
        self::assertIsArray($metadata);
        self::assertEquals(50.0, $metadata['msi'] ?? null);
        self::assertEquals(50.0, $metadata['coveredMsi'] ?? null);
    }

    /**
     * Verify analyse command renders mutation summary in text.
     *
     * @return void - Asserts success, MSI 50.00%, status counts, escaped and timed-out explanations, and a survived-mutant rule ID.
     */
    public function testAnalyseCommandRendersMutationSummaryInText(): void
    {
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/../../bin/gruff-php',
            'analyse',
            'tests/Fixtures/Source/Code',
            '--infection-report',
            'tests/Fixtures/Mutation/Infection/infection-valid.json',
            '--fail-on',
            'none',
            '--no-config',
        ], __DIR__ . '/../..');
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('Mutation', $process->getOutput());
        self::assertStringContainsString('MSI: 50.00%', $process->getOutput());
        self::assertStringContainsString('Statuses: escaped=1, killed=2, timed out=1', $process->getOutput());
        self::assertStringContainsString('Mutation escaped via Plus; tests did not fail against this mutant.', $process->getOutput());
        self::assertStringContainsString('Mutation timed out via IntegerPlus; Infection exceeded the timeout before a clear test failure.', $process->getOutput());
        self::assertStringContainsString('mutation.survived-mutant', $process->getOutput());
    }

    /**
     * Verify analyse command renders score and mutation context in markdown.
     *
     * @return void - Asserts successful Markdown output includes score-driver guidance, MSI 50.00%, and mutation status counts.
     */
    public function testAnalyseCommandRendersScoreAndMutationContextInMarkdown(): void
    {
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/../../bin/gruff-php',
            'analyse',
            'tests/Fixtures/Source/Code',
            '--infection-report',
            'tests/Fixtures/Mutation/Infection/infection-valid.json',
            '--format',
            'markdown',
            '--fail-on',
            'none',
            '--no-config',
        ], __DIR__ . '/../..');
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertStringContainsString('**Score drivers:** Each pillar scores on the density of its weighted findings per evaluated file', $process->getOutput());
        self::assertStringContainsString('Mutation uses the supplied Infection MSI as the mutation pillar score.', $process->getOutput());
        self::assertStringContainsString('**Mutation:** MSI 50.00%', $process->getOutput());
        self::assertStringContainsString('**Mutation statuses:** escaped=1, killed=2, timed out=1.', $process->getOutput());
    }

    /**
     * Verify analyse command reports mutation budget and msi regression.
     *
     * @throws JsonException - If decoding the command's JSON output fails.
     *
     * @return void - Asserts a baseline delta of -30, an exceeded budget, and both corresponding finding rule IDs.
     */
    public function testAnalyseCommandReportsMutationBudgetAndMsiRegression(): void
    {
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/../../bin/gruff-php',
            'analyse',
            'tests/Fixtures/Source/Code',
            '--infection-report',
            'tests/Fixtures/Mutation/Infection/infection-valid.json',
            '--mutation-baseline',
            'tests/Fixtures/Mutation/Infection/infection-baseline.json',
            '--mutation-budget',
            '1',
            '--format',
            'json',
            '--fail-on',
            'none',
            '--no-config',
        ], __DIR__ . '/../..');
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        $report   = $this->decodeJsonOutput($process);
        $mutation = $this->decodedJsonObjectAt($report, 'extensions', 'php', 'topLevel', 'mutation');
        $findings = $report['findings'] ?? null;

        $baseline = $mutation['baseline'] ?? null;
        $budget   = $mutation['budget'] ?? null;
        self::assertIsArray($baseline);
        self::assertIsArray($budget);
        self::assertEquals(-30.0, $baseline['delta'] ?? null);
        self::assertSame(true, $budget['exceeded'] ?? null);
        self::assertIsArray($findings);

        $ruleIds = array_map(
            static fn (mixed $finding): mixed => is_array($finding) ? ($finding['ruleId'] ?? null) : null,
            $findings,
        );

        self::assertContains('mutation.budget-exceeded', $ruleIds);
        self::assertContains('mutation.msi-regression', $ruleIds);
    }
}

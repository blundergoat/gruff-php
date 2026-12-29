<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use Symfony\Component\Process\Process;

/** Exercises baseline writes through the installed CLI and reads back the user's file. */
final class BaselineWriteTest extends CliTestCase
{
    /**
     * A focused save must not silently remove the other file's reviews.
     *
     * @return void
     */
    public function testNarrowedSaveRequiresForceOnlyForLostReviews(): void
    {
        $project = $this->createBaselineProject();

        try {
            $config = "schemaVersion: gruff-php.config.v0.1\nrules:\n  size.method-length:\n    threshold: 2\n    severity: warning\n";
            file_put_contents($project . '/.gruff-php.yaml', $config);
            file_put_contents($project . '/loose.yaml', str_replace('threshold: 2', 'threshold: 80', $config));
            copy($project . '/src/OrderCalculator.php', $project . '/Other.php');
            file_put_contents($project . '/legacy.json', '{"schemaVersion":"gruff.baseline.v2","groups":[]}');
            $path = $project . '/gruff-baseline.json';
            $save = ['analyse', '--generate-baseline', 'gruff-baseline.json'];
            $this->runInProject($project, $save);
            $before = file_get_contents($path);
            self::assertIsString($before);
            foreach ([['src'], ['src', '--migrate-baseline', 'legacy.json'], ['--profile', 'security'], ['--include-rule', 'size.method-length'], ['--no-config'], ['--config', 'loose.yaml'], ['--deep-scan-budget', '1:100000']] as $filter) {
                $attempt = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', ...$save, ...$filter], $project);
                $attempt->run();
                self::assertSame(2, $attempt->getExitCode(), implode(' ', $filter) . $attempt->getOutput());
                self::assertStringContainsString('--force', $attempt->getOutput() . $attempt->getErrorOutput());
                self::assertSame($before, file_get_contents($path));
            }
            $this->runInProject($project, [...$save, 'src', '--force']);
            $this->runInProject($project, [...$save, 'src']);
            self::assertNotSame($before, file_get_contents($path));
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Preserve a review when the override hides it and the ordinary project scan skips deep analysis.
     *
     * @return void
     */
    public function testBoundedOrdinaryComparisonPreservesReviewedMethod(): void
    {
        $project = $this->createBaselineProject();
        try {
            $config = "schemaVersion: gruff-php.config.v0.1\nrules:\n  size.method-length:\n    threshold: 2\n    severity: warning\n";
            file_put_contents($project . '/.gruff-php.yaml', $config);
            file_put_contents($project . '/loose.yaml', str_replace('threshold: 2', 'threshold: 80', $config));
            $save = ['analyse', '--include-rule', 'size.method-length', '--generate-baseline', 'reviews.json'];
            $saved = $this->runInProject($project, $save);
            self::assertStringContainsString('1 accepted', $saved->getOutput());
            $path = $project . '/reviews.json';
            $before = file_get_contents($path);
            file_put_contents($project . '/.gruff-php.yaml', $config . "deepScanBudget:\n  enabled: true\n  maxLines: 1\n  maxBytes: 99\n");
            $attempt = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', ...$save, '--config', 'loose.yaml'], $project);
            $attempt->run();
            self::assertSame(2, $attempt->getExitCode());
            self::assertStringContainsString('--force', $attempt->getOutput() . $attempt->getErrorOutput());
            self::assertSame($before, file_get_contents($path));
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Mutation findings can only be retired after a scan with mutation data.
     *
     * @return void
     */
    public function testMissingInfectionReportPreservesSurvivorReviews(): void
    {
        $project = $this->createBaselineProject();
        try {
            $report = file_get_contents(self::PROJECT_ROOT . '/tests/Fixtures/Mutation/Infection/infection-valid.json');
            self::assertIsString($report);
            file_put_contents($project . '/infection.json', str_replace('tests/Fixtures/Source/Code/', 'src/', $report));
            $save = ['analyse', 'src/OrderCalculator.php', '--generate-baseline', 'reviews.json', '--fail-on', 'none'];
            $this->runInProject($project, [...$save, '--infection-report', 'infection.json']);
            $path = $project . '/reviews.json';
            $before = file_get_contents($path);
            self::assertIsString($before);
            self::assertStringContainsString('mutation.survived-mutant', $before);
            $attempt = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', ...$save], $project);
            $attempt->run();
            self::assertSame(2, $attempt->getExitCode());
            self::assertStringContainsString('--force', $attempt->getOutput() . $attempt->getErrorOutput());
            self::assertSame($before, file_get_contents($path));
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Stored findings no longer trip the CLI gate. A typed file may live outside this checkout.
     *
     * @return void
     */
    public function testOutsideWriteReceiptAndRescan(): void
    {
        $project = $this->createBaselineProject();
        $outside = $this->tempDir();
        $path    = $outside . '/reviews.json';

        try {
            file_put_contents($project . '/settings.yaml', "workers: 2\n");
            foreach ([['settings.yaml', '--generate-baseline'], ['--generate-baseline', 'settings.yaml']] as $operands) {
                $result = $this->runInProject($project, ['analyse', '--force', ...$operands]);
                self::assertStringContainsString('Baseline saved to gruff-baseline.json', $result->getOutput());
                self::assertSame("workers: 2\n", file_get_contents($project . '/settings.yaml'));
            }
            // PHP treats the text "0" as empty, but it is a file name like any other.
            $zero = $this->runInProject($project, ['analyse', 'src', '--fail-on', 'none', '--generate-baseline=0']);
            self::assertStringContainsString('Baseline saved to 0 (', $zero->getOutput());
            // The flag before it takes an optional value too, and must not take the folder.
            $interactive = ['analyse', '--force', '--format=html', '--report-interactive', '--generate-baseline', 'src', 'settings.yaml'];
            self::assertStringContainsString('</html>', $this->runInProject($project, $interactive)->getOutput());
            $saved = $this->runInProject($project, ['analyse', 'src', '--fail-on', 'advisory', '--generate-baseline', $path]);
            self::assertStringContainsString('accepted', $saved->getOutput());
            self::assertStringContainsString('--baseline ' . $path, $saved->getOutput());
            $loaded   = $this->runInProject($project, ['analyse', 'src', '--format', 'json', '--baseline', $path]);
            $report   = $this->decodeJsonOutput($loaded);
            $baseline = $this->decodedJsonObject($report['baseline'] ?? null);
            self::assertArrayNotHasKey('path', $baseline);
            self::assertTrue($baseline['applied'] ?? false);
            self::assertSame([], $report['findings'] ?? null);
        } finally {
            $this->removeDir($outside);
            $this->removeDir($project);
        }
    }

    /**
     * Run a successful write or rescan with the normal exit gate.
     *
     * @param string       $project - Working directory.
     * @param list<string> $args    - Arguments starting with the command.
     * @return Process - Completed command for output assertions.
     */
    private function runInProject(string $project, array $args): Process
    {
        return (new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', ...$args], $project))->mustRun();
    }
}

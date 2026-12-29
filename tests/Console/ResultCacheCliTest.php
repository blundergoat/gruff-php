<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use Symfony\Component\Process\Process;

/**
 * Covers the on-disk result cache through repeated scans and --no-cache output comparisons.
 * Checks cache-directory creation and finding counts after corrupt entries and a file edit.
 * Also compares bounded and unbounded scan reports when the deep-scan budget changes.
 */
final class ResultCacheCliTest extends CliTestCase
{
    /**
     * Project root of the throwaway cache fixture created per test.
     */
    private string $project = '';

    /**
     * Build a temporary project with one finding-bearing file and one clean file.
     *
     * @return void - Creates the temporary project and writes its README and two PHP fixtures.
     */
    protected function setUp(): void
    {
        $this->project = $this->tempDir();
        $this->writeProjectFile('README.md', "Cache fixture.\n");
        $this->writeProjectFile('src/Danger.php', $this->dangerSource());
        $this->writeProjectFile('src/Clean.php', $this->cleanSource(false));
    }

    /**
     * Remove the temporary fixture.
     *
     * @return void - Removes the per-test project tree when it exists.
     */
    protected function tearDown(): void
    {
        $this->removeDir($this->project);
    }

    /**
     * Verify the first scan creates the cache directory and the next scan emits identical stdout.
     *
     * @return void - Asserts first-run success, cache-directory existence and byte-identical scan stdout.
     */
    public function testWarmRunIsByteIdenticalToCold(): void
    {
        $cold = $this->runScan();
        self::assertSame(0, $cold->getExitCode(), $cold->getErrorOutput());
        self::assertDirectoryExists($this->project . '/.gruff-cache');

        $warm = $this->runScan();

        self::assertSame($cold->getOutput(), $warm->getOutput());
    }

    /**
     * Verify scanning after cache rows are corrupted succeeds and reports one finding.
     *
     * @return void - Asserts exit code zero and one finding after corrupting the cached finding rows.
     */
    public function testInvalidCacheFindingRowsAreTreatedAsMisses(): void
    {
        $this->writeInvalidCacheEntries();

        $warm = $this->runScan();

        self::assertSame(0, $warm->getExitCode(), $warm->getErrorOutput());
        self::assertCount(1, $this->decodeFindings($warm));
    }

    /**
     * Verify --no-cache preserves stdout from a scan with caching enabled.
     *
     * @return void - Asserts byte-identical stdout with caching enabled and with --no-cache.
     */
    public function testNoCacheMatchesCachedOutput(): void
    {
        $cached  = $this->runScan();
        $noCache = $this->runScan(['--no-cache']);

        self::assertSame($cached->getOutput(), $noCache->getOutput());
    }

    /**
     * Verify adding a suppressed file read to the clean file increases the reported finding count from one to two.
     *
     * @return void - Asserts one finding before the edit and two afterward.
     */
    public function testEditingAFileInvalidatesItsEntry(): void
    {
        $before = $this->decodeFindings($this->runScan());
        self::assertCount(1, $before);


        $this->writeProjectFile('src/Clean.php', $this->cleanSource(true));
        $after = $this->decodeFindings($this->runScan());

        self::assertCount(2, $after, 'A content change must invalidate the cached entry rather than serve stale findings.');
    }

    /**
     * Verify a cached scan notices that the project now has a README and a strict PHPUnit configuration.
     *
     * @return void - Asserts the project-level findings before the repair and none of them afterward.
     */
    public function testRepairingAProjectFileClearsItsCachedFinding(): void
    {
        unlink($this->project . '/README.md');
        $this->writeProjectFile('tests/OrderTest.php', "<?php\n");
        $this->writeProjectFile('phpunit.xml', '<phpunit/>');
        $scan           = [PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', '--fail-on', 'none', '--format', 'json'];
        $projectRuleIds = ['docs.missing-readme', 'test-quality.phpunit-deprecations-not-fatal', 'test-quality.phpunit-strict-flags-missing'];
        $before         = (new Process($scan, $this->project))->mustRun()->getOutput();

        $this->writeProjectFile('README.md', "Cache fixture.\n");
        $this->writeProjectFile('phpunit.xml', '<phpunit failOnRisky="true" failOnWarning="true" failOnDeprecation="true" beStrictAboutOutputDuringTests="true" beStrictAboutChangesToGlobalState="true"/>');
        $after = (new Process($scan, $this->project))->mustRun()->getOutput();

        foreach ($projectRuleIds as $ruleId) {
            self::assertStringContainsString($ruleId, $before);
            self::assertStringNotContainsString($ruleId, $after);
        }
    }

    /**
     * Verify a cached child class is judged again after its parent changes in another file.
     *
     * @return void - Asserts that the property is reported on the class that opens it, before and after the edit.
     */
    public function testEditingAParentClassRefreshesItsCachedChildren(): void
    {
        $this->writeProjectFile('composer.json', '{"autoload": {"psr-4": {"Shop\\\\": "src/"}}}');
        $this->writeProjectFile('src/Model.php', "<?php\nnamespace Shop;\nclass Model {\n    public string \$table = '';\n}\n");
        $this->writeProjectFile('src/Order.php', "<?php\nnamespace Shop;\nclass Order extends Model {\n    public string \$table = 'orders';\n}\n");
        $scan = [PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', 'src/Model.php', 'src/Order.php', '--include-rule', 'modernisation.public-property', '--fail-on', 'none', '--format', 'json'];

        self::assertSame(['src/Model.php'], array_column($this->decodeFindings((new Process($scan, $this->project))->mustRun()), 'file'));

        $this->writeProjectFile('src/Model.php', "<?php\nnamespace Shop;\nclass Model {\n}\n");

        self::assertSame(['src/Order.php'], array_column($this->decodeFindings((new Process($scan, $this->project))->mustRun()), 'file'));
    }

    /**
     * Verify an unprofiled scan with the explicit rule configuration creates the cache directory.
     *
     * @return void - Asserts successful execution and cache-directory existence with the explicit configuration.
     */
    public function testDefaultRunWritesCacheWithNoProjectRulesRegistered(): void
    {
        // Omit --profile to exercise cache-directory creation beyond the security-only scans.

        $process = new Process(
            [PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', 'src', '--config', self::PROJECT_ROOT . '/tests/Fixtures/Config/enable-default-off-rules.yaml', '--fail-on', 'none', '--format', 'json'],
            $this->project,
        );
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertDirectoryExists($this->project . '/.gruff-cache');
    }

    /**
     * Verify repeated bounded scans emit identical stdout with a bounded-scan diagnostic.
     * Disabling the budget must remove diagnostics and report the suppressed file read.
     *
     * @return void - Asserts bounded output stability and an unbounded report with no diagnostics and the error-suppression finding.
     */
    public function testDeepScanBudgetParticipatesInCacheIdentity(): void
    {
        $project = self::PROJECT_ROOT . '/tests/runtime-gruff-cache-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($project . '/src', 0777, true));
        // This fixture is a separate application nested inside the analyser's test tree.
        self::assertNotFalse(file_put_contents($project . '/composer.json', '{"name":"fixture/cache-budget"}'));
        self::assertNotFalse(file_put_contents($project . '/README.md', "Cache budget fixture.\n"));
        self::assertNotFalse(file_put_contents(
            $project . '/src/Danger.php',
            "<?php\n\$key = 'AKIAQ7R2M8N4P6T9V1X3';\neval(\$_GET['code']);\n",
        ));
        // No rule reports the eval() line, so the appended file read supplies the security finding asserted below.
        self::assertNotFalse(file_put_contents($project . '/src/Danger.php', "\$body = @file_get_contents(\$_GET['path']);\n", FILE_APPEND));

        try {
            $boundedArguments = [
                PHP_BINARY,
                self::PROJECT_ROOT . '/bin/gruff-php',
                'analyse',
                '--config', self::PROJECT_ROOT . '/tests/Fixtures/Config/enable-default-off-rules.yaml',
                '--profile',
                'security',
                '--format',
                'json',
                '--fail-on',
                'none',
                '--deep-scan-budget',
                '1:1',
                'src/Danger.php',
            ];
            $cold = new Process($boundedArguments, $project);
            $cold->run();
            $warm = new Process($boundedArguments, $project);
            $warm->run();

            self::assertSame(0, $cold->getExitCode(), $cold->getErrorOutput());
            self::assertSame($cold->getOutput(), $warm->getOutput());
            $boundedReport      = $this->decodeJsonOutput($warm);
            $boundedDiagnostics = $boundedReport['diagnostics'] ?? null;
            self::assertIsArray($boundedDiagnostics);
            $boundedDiagnostic = $boundedDiagnostics[0] ?? null;
            self::assertIsArray($boundedDiagnostic);
            self::assertSame('bounded-deep-scan', $boundedDiagnostic['type'] ?? null);

            $unbounded = new Process([
                PHP_BINARY,
                self::PROJECT_ROOT . '/bin/gruff-php',
                'analyse',
                '--config', self::PROJECT_ROOT . '/tests/Fixtures/Config/enable-default-off-rules.yaml',
                '--profile',
                'security',
                '--format',
                'json',
                '--fail-on',
                'none',
                '--deep-scan-budget',
                'off',
                'src/Danger.php',
            ], $project);
            $unbounded->run();
            $unboundedReport   = $this->decodeJsonOutput($unbounded);
            $unboundedFindings = $unboundedReport['findings'] ?? null;
            self::assertIsArray($unboundedFindings);
            $ruleIds = [];
            foreach ($unboundedFindings as $index => $finding) {
                self::assertIsArray($finding, sprintf('unbounded finding %s is not an array', (string)$index));
                $ruleIds[] = $finding['ruleId'] ?? null;
            }

            self::assertSame([], $unboundedReport['diagnostics'] ?? null);
            self::assertContains('security.error-suppression', $ruleIds);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Prime the cache and replace each cache entry with an invalid finding row.
     *
     * @return void - Overwrites the non-empty set of JSON cache entries with structurally invalid findings.
     */
    private function writeInvalidCacheEntries(): void
    {
        $cold = $this->runScan();
        self::assertSame(0, $cold->getExitCode(), $cold->getErrorOutput());

        foreach ($this->cacheEntryPaths() as $entry) {
            file_put_contents($entry, '[{}]');
        }
    }

    /**
     * Return cache entry paths after a cache-producing run.
     *
     * @return list<string> - non-empty list of cache entry paths.
     */
    private function cacheEntryPaths(): array
    {
        $entries = glob($this->project . '/.gruff-cache/*.json');
        self::assertIsArray($entries);
        self::assertNotSame([], $entries);

        return $entries;
    }

    /**
     * Run a security-profile scan, returning the completed process.
     *
     * @param list<string> $extraArgs - Arguments appended to the fixed analyse command.
     *
     * @return Process - Completed analyse process.
     */
    private function runScan(array $extraArgs = []): Process
    {
        $process = new Process(
            array_merge(
                [PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', 'src', '--config', self::PROJECT_ROOT . '/tests/Fixtures/Config/enable-default-off-rules.yaml', '--profile', 'security', '--fail-on', 'none', '--format', 'json'],
                $extraArgs,
            ),
            $this->project,
        );
        $process->run();

        return $process;
    }

    /**
     * Decode the findings array from an analyse JSON report.
     *
     * @param Process $process - Completed analyse process whose stdout holds the JSON report.
     *
     * @return list<mixed> - Reindexed findings; empty for non-array reports or absent or null findings.
     */
    private function decodeFindings(Process $process): array
    {
        $decoded  = json_decode($process->getOutput(), true);
        $findings = is_array($decoded) ? ($decoded['findings'] ?? []) : [];
        self::assertIsArray($findings);

        // Re-index to a 0-based list so positional assertions stay stable regardless of source keys.
        return array_values($findings);
    }

    /**
     * Source for a file carrying one security finding (a file read behind the error-suppression operator).
     *
     * @return string - Fixture source whose suppressed file read supplies the initial security finding.
     */
    private function dangerSource(): string
    {
        return "<?php\n\nnamespace Demo;\n\n/**\n * Danger fixture with a security finding.\n */\nclass Danger\n{\n    /**\n     * Read a file without reporting a failed read.\n     *\n     * @param string \$path File to read.\n     * @return string|false File contents, or false when the read fails.\n     */\n    public function read(string \$path): string|false\n    {\n        return @file_get_contents(\$path);\n    }\n}\n";
    }

    /**
     * Source for the second file, optionally carrying a security finding.
     *
     * @param bool $shouldIncludeFinding - Whether to include a suppressed file read.
     *
     * @return string - Fixture source with an add() method and an optional suppressed file read.
     */
    private function cleanSource(bool $shouldIncludeFinding): string
    {
        $method = $shouldIncludeFinding
            ? "\n    /**\n     * Read a file without reporting a failed read.\n     *\n     * @param string \$path File to read.\n     * @return string|false File contents, or false when the read fails.\n     */\n    public function read(string \$path): string|false\n    {\n        return @file_get_contents(\$path);\n    }\n"
            : '';

        return "<?php\n\nnamespace Demo;\n\n/**\n * Clean fixture.\n */\nclass Clean\n{\n    /**\n     * Add one to the amount.\n     *\n     * @param int \$amount Amount to increment.\n     * @return int Incremented amount.\n     */\n    public function add(int \$amount): int\n    {\n        return \$amount + 1;\n    }\n{$method}}\n";
    }

    /**
     * Write a fixture file, creating parent directories as needed.
     *
     * @param string $path     - Project-relative file path.
     * @param string $contents - Complete replacement contents for the fixture file.
     *
     * @return void - Creates missing parent directories and writes or replaces the fixture file.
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

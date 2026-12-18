<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

/**
 * Compares scan reports, exit codes and rule invocation counts with one or four processors available.
 * One processor keeps the scan in the original process. Four allow workers on supported Linux builds.
 */
final class AnalyseCliWorkersTest extends CliTestCase
{
    /**
     * The runner sets the available processor count and leaves the worker policy in control of forking.
     */
    private const RUNNER = __DIR__ . '/analyse-with-processor-count.php';

    /**
     * Project root of the throwaway fixture created per test.
     */
    private string $project = '';

    /**
     * Omit the README to trigger a project-wide finding and include two files that produce parse diagnostics.
     *
     * @return void - Creates the temporary project and writes its twelve source files.
     */
    protected function setUp(): void
    {
        $this->project = $this->tempDir();
        self::assertTrue(mkdir($this->project . '/src'));

        // Vary file sizes so the scan has to divide an uneven workload.
        foreach (range(1, 10) as $number) {
            $methods = '';

            foreach (range(1, $number) as $methodNumber) {
                $methods .= "    public function total{$methodNumber}(array \$x): int\n    {\n        return count(\$x) + {$methodNumber};\n    }\n";
            }

            file_put_contents(
                sprintf('%s/src/Order%02d.php', $this->project, $number),
                sprintf("<?php\n\ndeclare(strict_types=1);\n\nnamespace App;\n\nfinal class Order%02d\n{\n%s}\n", $number, $methods),
            );
        }

        file_put_contents($this->project . '/src/Broken.php', "<?php\n\nfunction broken( {\n");
        file_put_contents($this->project . '/src/Nul.php', "<?php\n\n\$value = 'a\0b';\n");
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
     * Changing the processor count must leave the report and the exit code unchanged.
     *
     * @return void - Asserts equal stdout, stderr and exit code, one missing-README finding, and both parse diagnostics.
     */
    public function testOneWorkerAndFourGiveTheSameReportAndExitCode(): void
    {
        $one  = $this->runScan(1, ['--no-cache']);
        $four = $this->runScan(4, ['--no-cache']);

        self::assertSame($one->getOutput(), $four->getOutput());
        self::assertSame($one->getErrorOutput(), $four->getErrorOutput());
        self::assertSame(2, $one->getExitCode(), $one->getErrorOutput());
        self::assertSame(2, $four->getExitCode(), $four->getErrorOutput());

        $report = $this->decodeJsonOutput($four);

        // A project-wide finding belongs in the report once, even when several workers scan the files.
        self::assertCount(1, array_keys($this->columnOf($report, 'findings', 'ruleId'), 'docs.missing-readme', true));
        self::assertSame(['src/Broken.php', 'src/Nul.php'], $this->columnOf($report, 'diagnostics', 'file'));
    }

    /**
     * A missing worker stream function must leave the single-process report intact, including both parse errors.
     *
     * @param string $function - Worker function disabled at PHP startup for the multi-processor run.
     *
     * @return void - Asserts identical output, empty stderr and the fixture's usual exit code.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    #[TestWith(['stream_socket_pair'])]
    #[TestWith(['stream_set_chunk_size'])]
    #[TestWith(['stream_select'])]
    public function testDisabledStreamFunctionPreservesSingleProcessReport(string $function): void
    {
        $arguments = ['--no-cache'];
        $reference = $this->runScan(1, $arguments);
        $fallback  = $this->runScan(4, $arguments, ['-d', 'disable_functions=' . $function]);

        // Both malformed inputs still produce diagnostics, so a successful fallback exits with code 2.
        self::assertSame(2, $fallback->getExitCode(), $fallback->getErrorOutput());
        self::assertSame('', $fallback->getErrorOutput());
        self::assertSame($reference->getOutput(), $fallback->getOutput());
    }

    /**
     * Compares cache-enabled scans with an uncached single-process scan before and after Order stops reading Totals::LIMIT.
     *
     * @return void - Removing the only read restores the warning even though the trait file stays unchanged.
     */
    public function testTraitReadsSurviveWorkersAndChangesToACachedProject(): void
    {
        $traitPath    = $this->project . '/src/Totals.php';
        $consumerPath = $this->project . '/src/Order.php';
        file_put_contents($traitPath, '<?php trait Totals { private const LIMIT = 10; }');
        file_put_contents($consumerPath, '<?php class Order { use Totals; public function limit() { return self::LIMIT; } }');
        $args   = ['--include-rule', 'dead-code.unused-private-constant'];
        $serial = $this->runScan(1, [...$args, '--no-cache']);
        self::assertSame([], $this->columnOf($this->decodeJsonOutput($serial), 'findings', 'symbol'));
        foreach ([4, 1, 4] as $processors) {
            self::assertSame($serial->getOutput(), $this->runScan($processors, $args)->getOutput());
        }

        file_put_contents($consumerPath, '<?php class Order { use Totals; public function limit() { return 10; } }');
        $changed = $this->runScan(4, $args);
        self::assertSame(['Totals::LIMIT'], $this->columnOf($this->decodeJsonOutput($changed), 'findings', 'symbol'));
        self::assertSame($changed->getOutput(), $this->runScan(1, [...$args, '--no-cache'])->getOutput());
    }

    /**
     * Check that populating the cache leaves the next scan's report and exit code unchanged.
     *
     * @return void - Asserts one cache entry per parsed file after the first scan, then equal stdout and exit code on the second.
     */
    public function testFourWorkersFillACacheThatReplaysTheSameReport(): void
    {
        $cold    = $this->runScan(4, []);
        $entries = glob($this->project . '/.gruff-cache/*.json');
        $warm    = $this->runScan(4, []);

        // Workers may try to create the same cache directory at the same time.
        self::assertSame('', $cold->getErrorOutput());
        // Only the ten files that parsed successfully qualify for the cache.
        self::assertIsArray($entries);
        self::assertCount(10, $entries);
        self::assertSame($cold->getOutput(), $warm->getOutput());
        self::assertSame($cold->getExitCode(), $warm->getExitCode());
    }

    /**
     * Check that combining worker results preserves the number of times each rule ran.
     *
     * @return void - Asserts the same nonempty map of rule IDs to invocation counts for both processor settings.
     */
    public function testRuleInvocationCountsMatchBetweenOneWorkerAndFour(): void
    {
        $arguments = ['--no-cache', '--print-runtime', '--runtime-mode=detailed'];
        $one       = $this->ruleInvocations($this->runScan(1, $arguments));
        $four      = $this->ruleInvocations($this->runScan(4, $arguments));

        self::assertNotSame([], $one);
        self::assertSame($one, $four);
    }

    /**
     * Scan only src so the cache directory created on the first run stays out of the second report.
     *
     * @param int          $processors - Available processor count supplied to the worker policy.
     * @param list<string> $extraArgs  - Arguments appended to the fixed analyse command.
     * @param list<string> $phpArgs    - PHP startup options for this scan only.
     *
     * @return Process - Completed analyse process.
     */
    private function runScan(int $processors, array $extraArgs, array $phpArgs = []): Process
    {
        $process = new Process(
            [
                PHP_BINARY,
                ...$phpArgs,
                self::RUNNER,
                (string)$processors,
                'analyse',
                'src',
                '--no-config',
                '--no-baseline',
                '--no-interaction',
                '--format=json',
                '--fail-on=none',
                ...$extraArgs,
            ],
            $this->project,
        );
        $process->run();

        return $process;
    }

    /**
     * Read one field from every row of a report section.
     *
     * @param array<string, mixed> $report  - Decoded analyse JSON report.
     * @param string               $section - Report key holding a list of rows, such as findings.
     * @param string               $field   - Row key to read.
     *
     * @return list<mixed> - The field of each row, in report order; null where a row lacks it.
     */
    private function columnOf(array $report, string $section, string $field): array
    {
        $rows = $report[$section] ?? null;
        self::assertIsArray($rows);
        $column = [];

        foreach ($rows as $row) {
            self::assertIsArray($row, "every {$section} row must be an object");
            $column[] = $row[$field] ?? null;
        }

        return $column;
    }

    /**
     * Read the per-rule invocation counts from the runtime payload a scan printed last on stderr.
     *
     * @param Process $process - Completed analyse process run with the detailed runtime payload.
     *
     * @return array<string, int> - Invocation count by rule ID, sorted by rule ID.
     */
    private function ruleInvocations(Process $process): array
    {
        $lines   = explode("\n", trim($process->getErrorOutput()));
        $payload = json_decode($lines[count($lines) - 1], true);
        self::assertIsArray($payload, $process->getErrorOutput());
        $rules = $payload['rules'] ?? null;
        self::assertIsArray($rules);
        $invocations = [];

        foreach ($rules as $rule) {
            self::assertIsArray($rule, 'every rule row must be an object');
            $ruleId = $rule['ruleId'] ?? null;
            $count  = $rule['invocations'] ?? null;
            self::assertIsString($ruleId, 'every rule row must name its rule');
            self::assertIsInt($count, "{$ruleId} must report a whole number of invocations");
            $invocations[$ruleId] = $count;
        }

        ksort($invocations);

        return $invocations;
    }
}

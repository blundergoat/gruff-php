<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use Symfony\Component\Process\Process;

/**
 * Covers scans whose files are shared among forked worker processes.
 * Compares one worker with four on a project that has no README, a file that fails to parse and a file holding a NUL byte.
 * Checks the report, the exit code, the result cache the workers fill, and the per-rule invocation counts.
 */
final class AnalyseCliWorkersTest extends CliTestCase
{
    /**
     * Entry script that runs the command line as if the machine offered the number of processors given first.
     */
    private const RUNNER = __DIR__ . '/analyse-with-processor-count.php';

    /**
     * Project root of the throwaway fixture created per test.
     */
    private string $project = '';

    /**
     * Build a temporary project of twelve PHP files of different sizes, two of which cannot be parsed, and no README.
     *
     * @return void - Creates the temporary project and writes its twelve source files.
     */
    protected function setUp(): void
    {
        $this->project = $this->tempDir();
        self::assertTrue(mkdir($this->project . '/src'));

        // Ten classes that grow by one undocumented method each, so the workers get shares of different sizes.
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
     * Verify one worker and four print the same report and exit with the same code.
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

        // Each worker meets a project with no README; the report must still say so once.
        self::assertCount(1, array_keys($this->columnOf($report, 'findings', 'ruleId'), 'docs.missing-readme', true));
        self::assertSame(['src/Broken.php', 'src/Nul.php'], $this->columnOf($report, 'diagnostics', 'file'));
    }

    /**
     * Verify a second scan replays the cache four workers filled and prints the same report.
     *
     * @return void - Asserts one cache entry per parsed file after the first scan, then equal stdout and exit code on the second.
     */
    public function testFourWorkersFillACacheThatReplaysTheSameReport(): void
    {
        $cold    = $this->runScan(4, []);
        $entries = glob($this->project . '/.gruff-cache/*.json');
        $warm    = $this->runScan(4, []);

        // Workers that store their first entries together must not print a warning about the cache directory.
        self::assertSame('', $cold->getErrorOutput());
        // The two files that cannot be parsed are never cached.
        self::assertIsArray($entries);
        self::assertCount(10, $entries);
        self::assertSame($cold->getOutput(), $warm->getOutput());
        self::assertSame($cold->getExitCode(), $warm->getExitCode());
    }

    /**
     * Verify the detailed runtime payload counts the same rule invocations with one worker and with four.
     *
     * @return void - Asserts a nonempty map of rule IDs to invocation counts that is equal for both worker counts.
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
     * Run a JSON scan of the fixture's src folder with a fixed number of processors.
     * Scanning the folder keeps the cache directory the first scan creates out of the second scan's report.
     *
     * @param int          $processors - Processors the command line should believe the machine offers.
     * @param list<string> $extraArgs  - Arguments appended to the fixed analyse command.
     *
     * @return Process - Completed analyse process.
     */
    private function runScan(int $processors, array $extraArgs): Process
    {
        $process = new Process(
            [
                PHP_BINARY,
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

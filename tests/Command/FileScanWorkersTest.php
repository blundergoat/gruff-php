<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Command;

use Closure;
use GruffPhp\Cli\Command\FileScanWorkers;
use GruffPhp\Cli\Command\Runtime\RuleCallRecorder;
use GruffPhp\Cli\Command\ScanWorkerPolicy;
use GruffPhp\Engine\Analysis\RunDiagnostic;
use GruffPhp\Engine\Source\SourceFile;
use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Rules\Shared\RuleRunnerObserver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Covers the join of per-file scan results when the files are shared among forked workers.
 * Checks input order, the single-process path, and the timed rule calls workers send back.
 * Checks that the parent analyses the files of a killed worker and that a file that throws still fails the scan.
 *
 * @phpstan-import-type FileScanOutcome from \GruffPhp\Cli\Command\StreamedFileScanner
 */
final class FileScanWorkersTest extends TestCase
{
    /**
     * Verify four workers return every file's findings, diagnostics and counts in input order.
     *
     * @return void - Asserts findings equal to a one-worker scan, diagnostics in input order, full counts, and four worker processes.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testFourWorkersJoinEveryFileInInputOrder(): void
    {
        $files = self::files(12);
        $one   = (new FileScanWorkers(new ScanWorkerPolicy(1, 'Linux', true)))->scan($files, self::scanner(), null, true);
        $four  = (new FileScanWorkers(new ScanWorkerPolicy(4, 'Linux', true)))->scan($files, self::scanner(), null, true);

        self::assertEquals($one['findings'], $four['findings']);
        self::assertSame(self::displayPaths($files), self::diagnosticPaths($four['diagnostics']));
        self::assertSame(self::displayPaths($files), $four['parsedPaths']);
        self::assertSame(8, $four['evaluatedCount']);

        $processIds = array_unique(self::analysingProcessIds($four['diagnostics']));
        self::assertCount(4, $processIds);
        self::assertNotContains((string)getmypid(), $processIds);
    }

    /**
     * Verify the scan stays in the calling process whenever the policy or the rules rule out workers.
     *
     * @param ScanWorkerPolicy $scanWorkerPolicy - Policy with the machine facts of the case.
     * @param int              $fileCount        - Files to scan.
     * @param bool             $canSplit         - Whether the enabled rules allow workers.
     *
     * @return void - Asserts every file was analysed by the test's own process.
     */
    #[DataProvider('oneProcessProvider')]
    public function testScanStaysInTheCallingProcess(ScanWorkerPolicy $scanWorkerPolicy, int $fileCount, bool $canSplit): void
    {
        $totals = (new FileScanWorkers($scanWorkerPolicy))->scan(self::files($fileCount), self::scanner(), null, $canSplit);

        self::assertSame(array_fill(0, $fileCount, (string)getmypid()), self::analysingProcessIds($totals['diagnostics']));
    }

    /**
     * Supplies each case in which no worker may be forked.
     *
     * @return array<string, array{ScanWorkerPolicy, int, bool}> - Policy, file count and whether the rules allow workers, by case name.
     */
    public static function oneProcessProvider(): array
    {
        return [
            'a one-file scan' => [new ScanWorkerPolicy(4, 'Linux', true), 1, true],
            'a platform other than Linux' => [new ScanWorkerPolicy(4, 'Darwin', true), 12, true],
            'a build without pcntl' => [new ScanWorkerPolicy(4, 'Linux', false), 12, true],
            'one processor' => [new ScanWorkerPolicy(1, 'Linux', true), 12, true],
            'rules that carry state between files' => [new ScanWorkerPolicy(4, 'Linux', true), 12, false],
        ];
    }

    /**
     * Verify the parent analyses the files a killed worker never reported.
     *
     * @return void - Asserts findings equal to a one-worker scan, diagnostics in input order, and the killed worker's file analysed by the parent.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testParentAnalysesTheFilesOfAKilledWorker(): void
    {
        $files    = self::files(12);
        $parentId = getmypid();
        $scanFile = self::scanner();
        // The worker that reaches the sixth file dies there, as if the operating system had killed it.
        $dyingScanner = static function (SourceFile $file, ?RuleRunnerObserver $ruleRunnerObserver) use ($scanFile, $parentId): array {
            if ($file->displayPath === 'src/File05.php' && getmypid() !== $parentId) {
                posix_kill(posix_getpid(), SIGKILL);
            }

            return $scanFile($file, $ruleRunnerObserver);
        };

        $one  = (new FileScanWorkers(new ScanWorkerPolicy(1, 'Linux', true)))->scan($files, $scanFile, null, true);
        $four = (new FileScanWorkers(new ScanWorkerPolicy(4, 'Linux', true)))->scan($files, $dyingScanner, null, true);

        self::assertEquals($one['findings'], $four['findings']);
        self::assertSame(self::displayPaths($files), self::diagnosticPaths($four['diagnostics']));
        self::assertSame((string)$parentId, self::analysingProcessIds($four['diagnostics'])[5]);
    }

    /**
     * Keeps a child-only PHP fatal off both report streams and retries its file in the parent.
     * @return void - Asserts the parent emits only its complete JSON result and exits successfully.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testWorkerFatalDoesNotCorruptTheParentReport(): void
    {
        $code = <<<'PHP'
require $argv[1];
$parentId = getmypid();
$files = [
    new \GruffPhp\Engine\Source\SourceFile('/unused/a.php', 'a.php'),
    new \GruffPhp\Engine\Source\SourceFile('/unused/b.php', 'b.php'),
];
$scan = static function ($file) use ($parentId): array {
    $isChild = getmypid() !== $parentId;
    if ($isChild && $file->displayPath === 'a.php') {
        strlen(str_repeat('x', 64 * 1024 * 1024));
    }
    return ['findings' => [], 'diagnostics' => [], 'parsed' => 1, 'evaluated' => $isChild ? 0 : 1];
};
$policy = new \GruffPhp\Cli\Command\ScanWorkerPolicy(2, 'Linux', true);
echo json_encode((new \GruffPhp\Cli\Command\FileScanWorkers($policy))->scan($files, $scan, null, true));
PHP;
        $process = new Process([
            PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=1', '-d', 'memory_limit=32M',
            '-r', $code, dirname(__DIR__, 2) . '/vendor/autoload.php',
        ]);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame('', $process->getErrorOutput());
        self::assertSame('{"findings":[],"diagnostics":[],"parsedPaths":["a.php","b.php"],"evaluatedCount":1}', $process->getOutput());
    }

    /**
     * Verify a file that throws in a worker fails the scan, as it does without workers.
     *
     * @return void - Asserts the scan throws the file's own exception.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testFileThatThrowsInAWorkerFailsTheScan(): void
    {
        $scanFile        = self::scanner();
        $throwingScanner = static function (SourceFile $file, ?RuleRunnerObserver $ruleRunnerObserver) use ($scanFile): array {
            if ($file->displayPath === 'src/File05.php') {
                throw new RuntimeException('cannot analyse src/File05.php');
            }

            return $scanFile($file, $ruleRunnerObserver);
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot analyse src/File05.php');

        (new FileScanWorkers(new ScanWorkerPolicy(4, 'Linux', true)))->scan(self::files(12), $throwingScanner, null, true);
    }

    /**
     * Verify the observer receives the same timed rule calls from four workers as from one.
     *
     * @return void - Asserts twelve calls and the same rule IDs and durations for both worker counts.
     */
    #[RequiresOperatingSystemFamily('Linux')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function testObserverReceivesTheRuleCallsWorkersTimed(): void
    {
        $files    = self::files(12);
        $fromOne  = new RuleCallRecorder();
        $fromFour = new RuleCallRecorder();
        (new FileScanWorkers(new ScanWorkerPolicy(1, 'Linux', true)))->scan($files, self::scanner(), $fromOne, true);
        (new FileScanWorkers(new ScanWorkerPolicy(4, 'Linux', true)))->scan($files, self::scanner(), $fromFour, true);

        $callsFromOne  = $fromOne->calls();
        $callsFromFour = $fromFour->calls();
        // Workers can report in a different order. Sort the calls before comparing their values and counts.
        sort($callsFromOne);
        sort($callsFromFour);

        self::assertCount(12, $callsFromFour);
        self::assertSame($callsFromOne, $callsFromFour);
    }

    /**
     * Build the file list of a scan; the files need not exist, because the scanner under test never opens them.
     *
     * @param int $count - Number of files.
     *
     * @return list<SourceFile> - Files named src/File00.php onwards, in input order.
     */
    private static function files(int $count): array
    {
        $files = [];

        for ($number = 0; $number < $count; $number++) {
            $files[] = new SourceFile(sprintf('/nonexistent/src/File%02d.php', $number), sprintf('src/File%02d.php', $number));
        }

        return $files;
    }

    /**
     * Build a stand-in for the per-file scanner that identifies the worker that handled each file.
     *
     * A file reports as many findings as its number modulo three, one timed rule call, and one diagnostic that
     * names the process that analysed it. Every third file counts as parsed but not scored.
     *
     * @return Closure(SourceFile, RuleRunnerObserver|null): FileScanOutcome - Scanner to pass to FileScanWorkers::scan().
     */
    private static function scanner(): Closure
    {
        return static function (SourceFile $file, ?RuleRunnerObserver $ruleRunnerObserver): array {
            $number   = (int)substr($file->displayPath, 8, 2);
            $findings = [];

            // The bytes, nested metadata and null line are the values most likely to change on the way through a socket.
            for ($index = 0; $index < $number % 3; $index++) {
                $findings[] = new Finding(
                    ruleId:           'docs.example',
                    message:          "Finding {$index} with a byte that is not UTF-8: \xC5",
                    filePath:         $file->displayPath,
                    line:             $index === 0 ? null : $number,
                    severity:         Severity::Warning,
                    pillar:           Pillar::Documentation,
                    tier:             RuleTier::V01,
                    confidence:       Confidence::High,
                    endLine:          $number + 1,
                    column:           $index,
                    symbol:           "File{$number}::example",
                    remediation:      $index === 0 ? null : 'Describe the example.',
                    secondaryPillars: [Pillar::Security],
                    metadata:         ['names' => ['first', 'second'], 'ratio' => 0.5, 'isExample' => true, 'missing' => null],
                );
            }

            $ruleRunnerObserver?->onRuleExecuted('docs.example', $number + 1);

            return [
                'findings' => $findings,
                'diagnostics' => [new RunDiagnostic('analysed-by', (string)getmypid(), $file->displayPath, $number, null, false)],
                'parsed' => 1,
                'evaluated' => $number % 3 === 0 ? 0 : 1,
            ];
        };
    }

    /**
     * List the display paths of the files, in input order.
     *
     * @param list<SourceFile> $files - Files of a scan.
     *
     * @return list<string> - Each file's display path.
     */
    private static function displayPaths(array $files): array
    {
        return array_map(static fn (SourceFile $file): string => $file->displayPath, $files);
    }

    /**
     * List the file each diagnostic belongs to, in the order the scan returned them.
     *
     * @param list<RunDiagnostic> $diagnostics - Diagnostics a scan returned.
     *
     * @return list<string|null> - Each diagnostic's file path.
     */
    private static function diagnosticPaths(array $diagnostics): array
    {
        return array_map(static fn (RunDiagnostic $diagnostic): ?string => $diagnostic->filePath, $diagnostics);
    }

    /**
     * List the process that analysed each file, which the stand-in scanner writes into its diagnostic.
     *
     * @param list<RunDiagnostic> $diagnostics - Diagnostics a scan returned.
     *
     * @return list<string> - The analysing process ID of each file, in input order.
     */
    private static function analysingProcessIds(array $diagnostics): array
    {
        return array_map(static fn (RunDiagnostic $diagnostic): string => $diagnostic->message, $diagnostics);
    }
}

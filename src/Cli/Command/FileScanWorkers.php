<?php

declare(strict_types=1);

namespace GruffPhp\Cli\Command;

use Closure;
use GruffPhp\Cli\Command\Runtime\RuleCallRecorder;
use GruffPhp\Engine\Analysis\RunDiagnostic;
use GruffPhp\Engine\Source\SourceFile;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Rules\DeadCode\TraitMemberUsage;
use GruffPhp\Rules\Shared\RuleRunnerObserver;
use Throwable;

/**
 * Runs the per-file part of a streaming scan, in this process or shared among forked worker processes.
 *
 * Workers send each file's result over a socket as it finishes. The parent joins the results in input order.
 * If a worker stops before reporting a file, the parent analyses that file itself and lets any resulting failure surface normally.
 *
 * @phpstan-import-type FileScanOutcome from StreamedFileScanner
 * @phpstan-type FileScanner Closure(SourceFile, RuleRunnerObserver|null): FileScanOutcome
 * @phpstan-type ScanTotals array{findings: list<Finding>, diagnostics: list<RunDiagnostic>, parsedPaths: list<string>, evaluatedCount: int}
 */
final readonly class FileScanWorkers
{
    /**
     * Weight every file adds to its byte size when shares are balanced, standing for the fixed cost of opening and parsing a file.
     */
    private const FILE_WEIGHT = 4096;

    /**
     * Most bytes the parent takes from one worker's socket per read.
     */
    private const READ_BYTES = 1048576;

    /**
     * Hexadecimal digits in the length a worker writes before each record.
     */
    private const LENGTH_DIGITS = 8;

    /**
     * Failed waits on the worker sockets the parent tolerates in a row before it analyses the remaining files itself.
     */
    private const MAX_FAILED_WAITS = 100;

    /**
     * Takes the policy that sets the worker count; tests pass one with fixed machine facts.
     *
     * @param ScanWorkerPolicy $policy - Decides how many worker processes a scan of a given size may use.
     */
    public function __construct(private ScanWorkerPolicy $policy = new ScanWorkerPolicy())
    {
    }

    /**
     * Analyses every file and returns the joined result in input order, whatever the worker count.
     *
     * @param list<SourceFile>        $files              - Discovered files, in the order their results must be joined.
     * @param FileScanner             $scanFile           - Analyses one file; it runs in a worker process when the scan is shared.
     * @param RuleRunnerObserver|null $ruleRunnerObserver - Per-rule timing sink; null when this run isn't collecting per-rule timings.
     * @param bool                    $canSplit           - False keeps the scan in this process, for rules that carry state from file to file.
     *
     * @return ScanTotals - Findings before deduplication, run diagnostics, parsed paths and the scored file count.
     */
    public function scan(array $files, Closure $scanFile, ?RuleRunnerObserver $ruleRunnerObserver, bool $canSplit): array
    {
        $workerCount = $canSplit ? $this->policy->workerCount(count($files)) : 1;
        // With one worker, the join loop scans every file locally.
        $outcomes     = $workerCount < 2 ? [] : self::scanInWorkers(self::shares($files, $workerCount), $scanFile, $ruleRunnerObserver);
        $totals       = ['findings' => [], 'diagnostics' => [], 'parsedPaths' => [], 'evaluatedCount' => 0];
        $traitMembers = [];

        // Join results in input order. If a worker failed to report a file, scanning it here lets a repeat failure reach the caller.
        foreach ($files as $position => $file) {
            $outcome = $outcomes[$position] ?? $scanFile($file, $ruleRunnerObserver);
            unset($outcomes[$position]);
            array_push($totals['findings'], ...$outcome['findings']);
            array_push($traitMembers, ...($outcome['traitMembers'] ?? []));
            array_push($totals['diagnostics'], ...$outcome['diagnostics']);
            if ($outcome['parsed'] === 1) {
                $totals['parsedPaths'][] = $file->displayPath;
            }
            $totals['evaluatedCount'] += $outcome['evaluated'];
        }

        // A trait and its consumer may run on different workers. Wait for both before recommending a deletion.
        $totals['findings'] = TraitMemberUsage::resolve($totals['findings'], $traitMembers);
        return $totals;
    }

    /**
     * Distributes files by estimated scan cost, including the fixed overhead of opening each file.
     *
     * Assign the largest files first to the lightest share so a large file is less likely to leave one worker finishing alone.
     *
     * @param list<SourceFile> $files       - Discovered files in input order; at least as many as workers.
     * @param int<2, max>      $workerCount - Number of shares to make.
     *
     * @return list<array<int, SourceFile>> - Non-empty shares; each file appears once, keyed by its position in the input list.
     */
    private static function shares(array $files, int $workerCount): array
    {
        $weights = [];

        // Weigh each file by its bytes plus a fixed cost, so a share of many small files is not underestimated.
        foreach ($files as $position => $file) {
            $weights[$position] = self::FILE_WEIGHT + (is_file($file->absolutePath) ? (int)filesize($file->absolutePath) : 0);
        }

        // The sort is stable, so files of equal weight keep their input order and the shares are the same on every run.
        arsort($weights);
        $shares = array_fill(0, $workerCount, []);
        $loads  = array_fill(0, $workerCount, 0);

        foreach ($weights as $position => $weight) {
            $lightest                     = (int)array_search(min($loads), $loads, true);
            $shares[$lightest][$position] = $files[$position];
            $loads[$lightest] += $weight;
        }

        // Each worker analyses its share in input order.
        array_walk($shares, static fn (array &$share): bool => ksort($share));

        return $shares;
    }

    /**
     * Forks one worker per share and gathers what each sends back, then stops every worker.
     *
     * @param list<array<int, SourceFile>> $shares             - One share of the file list per worker, keyed by input position.
     * @param FileScanner                  $scanFile           - Analyses one file inside a worker.
     * @param RuleRunnerObserver|null      $ruleRunnerObserver - Receives the rule calls each worker recorded; null skips recording.
     *
     * @return array<int, FileScanOutcome> - Outcomes by input position, for the files a worker reported in full.
     */
    private static function scanInWorkers(array $shares, Closure $scanFile, ?RuleRunnerObserver $ruleRunnerObserver): array
    {
        $workers = self::startWorkers($shares, $scanFile, $ruleRunnerObserver !== null);

        try {
            return self::collect($workers['sockets'], $ruleRunnerObserver);
        } finally {
            // Leave no worker behind, whether the results arrived or reading them failed.
            self::stopWorkers($workers['sockets'], $workers['processIds']);
        }
    }

    /**
     * Forks a worker for each share until one cannot be started; the parent analyses the shares left over.
     *
     * @param list<array<int, SourceFile>> $shares      - One share of the file list per worker, keyed by input position.
     * @param FileScanner                  $scanFile    - Analyses one file inside a worker.
     * @param bool                         $recordCalls - Whether workers record their timed rule calls for the parent's observer.
     *
     * @return array{sockets: list<resource>, processIds: list<int>} - The parent's socket and the process ID of each started worker.
     */
    private static function startWorkers(array $shares, Closure $scanFile, bool $recordCalls): array
    {
        $parentId   = posix_getpid();
        $sockets    = [];
        $processIds = [];

        foreach ($shares as $share) {
            // A refused socket or fork, such as at a descriptor or process limit, raises a warning that must not reach the report.
            $pair      = self::withoutWarnings(static fn (): array|false => stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP));
            $processId = $pair === false ? -1 : self::withoutWarnings(pcntl_fork(...));

            // With no socket for results or no new process, the remaining shares stay with the parent.
            if ($pair === false || $processId < 0) {
                array_map(fclose(...), $pair === false ? [] : $pair);
                break;
            }

            // In the worker: drop the sockets that belong to the parent, analyse the share, and never return.
            if ($processId === 0) {
                array_map(fclose(...), [$pair[0], ...$sockets]);
                self::runWorker($pair[1], $share, $scanFile, $recordCalls, $parentId);
            }

            fclose($pair[1]);
            stream_set_chunk_size($pair[0], self::READ_BYTES);
            $sockets[]    = $pair[0];
            $processIds[] = $processId;
        }

        return ['sockets' => $sockets, 'processIds' => $processIds];
    }

    /**
     * Runs inside a forked worker: analyses the share, writes one record per file, and ends the process.
     *
     * The worker stops at the first file that throws or that it cannot report, and when its parent is gone.
     * It ends by killing itself, so the shutdown functions and destructors it inherited from the parent do
     * not run a second time.
     *
     * @param resource               $socket      - The worker's end of the socket pair.
     * @param array<int, SourceFile> $files       - The worker's share of the file list, keyed by input position.
     * @param FileScanner            $scanFile    - Analyses one file.
     * @param bool                   $recordCalls - Whether to record timed rule calls for the parent's observer.
     * @param int                    $parentId    - Process ID of the parent at fork time.
     *
     * @return never - The process ends here.
     */
    private static function runWorker($socket, array $files, Closure $scanFile, bool $recordCalls, int $parentId): never
    {
        // Only the parent publishes a report. A fatal PHP error can bypass the catch below.
        ini_set('display_errors', '0');
        ini_set('log_errors', '0');
        ob_start(static fn (): string => '', 4096);

        foreach ($files as $position => $file) {
            // A worker whose parent has died has no reader, so it stops before the next file.
            if (posix_getppid() !== $parentId) {
                break;
            }

            $recorder = $recordCalls ? new RuleCallRecorder() : null;

            try {
                $payload = FileScanRecord::encode($position, $scanFile($file, $recorder), $recorder?->calls() ?? []);
            } catch (Throwable) {
                // The parent analyses this file itself, so the error surfaces there as it does without workers.
                break;
            }

            $record = sprintf('%0' . self::LENGTH_DIGITS . 'x', strlen($payload)) . $payload;

            if (!self::writeRecord($socket, $record)) {
                break;
            }
        }

        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
    }

    /**
     * Sends a complete record, resuming when the stream accepts only part of it.
     *
     * @param resource $socket - Worker socket with the parent as reader.
     * @param string   $record - Length header followed by the encoded file result.
     *
     * @return bool - False when a write stops making progress and the parent must retry the file.
     */
    private static function writeRecord($socket, string $record): bool
    {
        $length = strlen($record);
        for ($offset = 0; $offset < $length; $offset += $written) {
            $written = self::withoutWarnings(static fn (): int|false => fwrite($socket, substr($record, $offset)));
            if ($written === false || $written === 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reads every worker's records until each socket closes, keeping the outcomes by input position.
     *
     * @param list<resource>          $sockets            - The parent's socket for each started worker.
     * @param RuleRunnerObserver|null $ruleRunnerObserver - Receives the rule calls each worker recorded; null when none were recorded.
     *
     * @return array<int, FileScanOutcome> - Outcomes by input position, for the files a worker reported in full.
     */
    private static function collect(array $sockets, ?RuleRunnerObserver $ruleRunnerObserver): array
    {
        $outcomes    = [];
        $buffers     = array_fill_keys(array_keys($sockets), '');
        $failedWaits = 0;

        // Read whichever workers have data, so none waits on a full socket while another is being read.
        while ($sockets !== [] && $failedWaits < self::MAX_FAILED_WAITS) {
            $readable    = self::waitForData($sockets);
            $failedWaits = $readable === null ? $failedWaits + 1 : 0;

            foreach ($readable ?? [] as $worker => $socket) {
                $chunk  = fread($socket, self::READ_BYTES);
                $buffer = is_string($chunk) && $chunk !== ''
                    ? self::takeRecords($buffers[$worker] . $chunk, $outcomes, $ruleRunnerObserver)
                    : null;

                // An empty read is the end of the worker's output; a damaged record ends trust in the rest of it.
                if ($buffer === null) {
                    unset($sockets[$worker]);
                    continue;
                }

                $buffers[$worker] = $buffer;
            }
        }

        return $outcomes;
    }

    /**
     * Waits until at least one worker socket has data or has closed.
     *
     * @param array<int, resource> $sockets - Open worker sockets, keyed by worker.
     *
     * @return array<int, resource>|null - Readable sockets with their keys, or null when the wait fails, for example after a signal.
     */
    private static function waitForData(array $sockets): ?array
    {
        $write  = null;
        $except = null;
        // Silence failed waits, such as a signal interrupting the call. The caller retries up to its consecutive failure limit.
        $ready = self::withoutWarnings(static function () use (&$sockets, &$write, &$except): int|false {
            return stream_select($sockets, $write, $except, null);
        });

        return $ready === false ? null : $sockets;
    }

    /**
     * Stores the outcome of every complete record in the buffer and returns the unfinished remainder.
     *
     * @param string                      $buffer             - Bytes read from one worker and not yet consumed.
     * @param array<int, FileScanOutcome> $outcomes           - Outcomes by input position, extended in place by each complete record.
     * @param RuleRunnerObserver|null     $ruleRunnerObserver - Receives the rule calls of each record; null when none were recorded.
     *
     * @return string|null - Bytes of a record still arriving, or null when the bytes are not what a worker writes.
     */
    private static function takeRecords(string $buffer, array &$outcomes, ?RuleRunnerObserver $ruleRunnerObserver): ?string
    {
        $offset = 0;
        $length = strlen($buffer);

        // Consume records while a whole one is buffered: a fixed-width hexadecimal length, then that many bytes.
        while ($length - $offset >= self::LENGTH_DIGITS) {
            $digits        = substr($buffer, $offset, self::LENGTH_DIGITS);
            $payloadLength = ctype_xdigit($digits) ? (int)hexdec($digits) : null;

            // The rest of this record has not arrived yet.
            if ($payloadLength !== null && $length - $offset - self::LENGTH_DIGITS < $payloadLength) {
                break;
            }

            $record = $payloadLength === null ? null : FileScanRecord::decode(substr($buffer, $offset + self::LENGTH_DIGITS, $payloadLength));

            // A length that is not hexadecimal, or bytes that are not a record, mean the stream is damaged.
            if ($record === null) {
                return null;
            }

            $outcomes[$record['position']] = $record['outcome'];
            $offset += self::LENGTH_DIGITS + $payloadLength;

            // Replay each timed call so the runtime breakdown includes the work done in child processes.
            foreach ($record['ruleCalls'] as [$ruleId, $durationNs]) {
                $ruleRunnerObserver?->onRuleExecuted($ruleId, $durationNs);
            }
        }

        return substr($buffer, $offset);
    }

    /**
     * Closes each worker's socket, ends the worker if it is still running, and collects its exit status.
     *
     * @param list<resource> $sockets    - The parent's socket for each started worker.
     * @param list<int>      $processIds - Process ID of each started worker.
     *
     * @return void - Every started worker has been reaped.
     */
    private static function stopWorkers(array $sockets, array $processIds): void
    {
        array_map(fclose(...), $sockets);

        // A finished worker has already killed itself; the signal only matters for one that is still running.
        foreach ($processIds as $processId) {
            posix_kill($processId, SIGKILL);
            pcntl_waitpid($processId, $status);
        }
    }

    /**
     * Runs a call whose warning would otherwise be printed into the report, and returns its result.
     *
     * @template TResult
     *
     * @param Closure(): TResult $call - Call that reports failure through its return value as well as a warning.
     *
     * @return TResult - Whatever the call returned.
     */
    private static function withoutWarnings(Closure $call): mixed
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}

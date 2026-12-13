<?php

declare(strict_types=1);

namespace GruffPhp\Cli\Command;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * Limits parallel scans on Linux to the available processors, the number of files and at most eight workers.
 * Other platforms and PHP builds missing a required function run the scan in the original process.
 */
final readonly class ScanWorkerPolicy
{
    /**
     * Upper limit on the number of workers per scan.
     */
    public const MAX_WORKERS = 8;

    /**
     * Calling a disabled function throws before the worker startup code can check for failure.
     */
    private const FORK_FUNCTIONS = [
        'pcntl_fork',
        'pcntl_waitpid',
        'posix_kill',
        'posix_getpid',
        'posix_getppid',
        'stream_socket_pair',
        'stream_set_chunk_size',
        'stream_select',
        // Symfony Process needs both functions to run nproc before workers start.
        'stream_set_blocking',
        'proc_close',
    ];

    /**
     * Callers can supply a processor count and fork support to skip the corresponding runtime checks.
     *
     * @param int|null  $availableProcessors - Processors available to this process. Null runs nproc if the scan can use workers.
     * @param string    $osFamily            - Operating-system family, as PHP_OS_FAMILY names it.
     * @param bool|null $canFork             - Whether PHP supports the worker setup. Null checks the required functions at runtime.
     */
    public function __construct(
        private ?int   $availableProcessors = null,
        private string $osFamily = PHP_OS_FAMILY,
        private ?bool  $canFork = null,
    ) {
    }

    /**
     * Decides whether to fork workers before the scan divides up the files.
     *
     * @param int $fileCount - Files the scan will analyse.
     *
     * @return int - 1 keeps the scan in this process. Values from 2 to 8 give the number of workers to fork.
     */
    public function workerCount(int $fileCount): int
    {
        // A second process cannot speed up one file, and forked workers are verified on Linux only.
        if ($fileCount < 2 || $this->osFamily !== 'Linux' || !($this->canFork ?? self::hasForkFunctions())) {
            return 1;
        }

        $processors = $this->availableProcessors ?? self::countAvailableProcessors();

        return max(1, min(self::MAX_WORKERS, $processors, $fileCount));
    }

    /**
     * Checks the functions used to count processors, start workers and exchange results over sockets.
     *
     * @return bool - False when a required function is missing or listed in disable_functions.
     */
    private static function hasForkFunctions(): bool
    {
        foreach (self::FORK_FUNCTIONS as $function) {
            if (!function_exists($function)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Uses nproc so the worker count respects CPU affinity limits.
     *
     * @return int - The processor count, or 1 if nproc fails or returns no positive integer.
     */
    private static function countAvailableProcessors(): int
    {
        try {
            $process = new Process(['nproc']);
            $process->run();
        } catch (Throwable) {
            // PHP may forbid starting subprocesses. The scan can still run in this process.
            return 1;
        }

        if (!$process->isSuccessful()) {
            return 1;
        }

        $count = filter_var(trim($process->getOutput()), FILTER_VALIDATE_INT);

        return is_int($count) && $count > 0 ? $count : 1;
    }
}

<?php

declare(strict_types=1);

namespace GruffPhp\Cli\Command;

use Symfony\Component\Process\Process;
use Throwable;

/**
 * Decides how many worker processes a scan may use.
 *
 * Linux scans can use up to eight workers, capped by the available processors and the number of files.
 * The scan stays in the calling process for fewer than two files, unsupported platforms, or unavailable process or CPU-count support.
 */
final readonly class ScanWorkerPolicy
{
    /**
     * Most worker processes one scan starts, however many processors the machine offers.
     */
    public const MAX_WORKERS = 8;

    /**
     * Functions the forked scan calls; a build or configuration missing any of them keeps the scan in one process.
     */
    private const FORK_FUNCTIONS = ['pcntl_fork', 'pcntl_waitpid', 'posix_kill', 'posix_getpid', 'posix_getppid'];

    /**
     * Takes the machine facts the count depends on; each default reads the real value when it is first needed.
     *
     * @param int|null  $availableProcessors - Processors this process may use; null asks `nproc` when a count is needed.
     * @param string    $osFamily            - Operating-system family, as PHP_OS_FAMILY names it.
     * @param bool|null $canFork             - Whether the process-control functions exist; null checks for them.
     */
    public function __construct(
        private ?int   $availableProcessors = null,
        private string $osFamily = PHP_OS_FAMILY,
        private ?bool  $canFork = null,
    ) {
    }

    /**
     * Returns how many worker processes should share a scan of the given number of files.
     *
     * @param int $fileCount - Files the scan will analyse.
     *
     * @return int - 1 keeps the scan in this process; 2 to 8 is the number of workers to fork.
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
     * Reports whether this PHP build offers every process-control function the forked scan calls.
     *
     * @return bool - False when one is missing, as on Windows builds or when `disable_functions` names it.
     */
    private static function hasForkFunctions(): bool
    {
        // One missing function is enough to keep the scan in one process.
        foreach (self::FORK_FUNCTIONS as $function) {
            if (!function_exists($function)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Asks `nproc` how many processors this process may use, which respects CPU affinity limits.
     *
     * @return int - The processor count, or 1 when `nproc` is missing, fails, or prints something else.
     */
    private static function countAvailableProcessors(): int
    {
        try {
            $process = new Process(['nproc']);
            $process->run();
        } catch (Throwable) {
            // A machine that cannot start `nproc` still scans, in one process.
            return 1;
        }

        // A failed `nproc` gives no count to trust.
        if (!$process->isSuccessful()) {
            return 1;
        }

        $count = filter_var(trim($process->getOutput()), FILTER_VALIDATE_INT);

        return is_int($count) && $count > 0 ? $count : 1;
    }
}

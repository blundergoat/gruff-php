<?php

declare(strict_types=1);

namespace GruffPhp\Support;

use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Runs commands that need Symfony Process pipes for Git comparisons, reports, dashboard scans and Infection.
 * PHP can disable functions that Symfony first calls after launch, when the child may already have written files.
 */
final class Subprocess
{
    /**
     * Checks the PHP functions needed to launch and monitor a child before it can change any files.
     *
     * @param bool $timed - Timed runs also require proc_terminate outside Windows.
     *
     * @return string|null - Names the first missing function, or null when all required functions are available.
     */
    public static function unavailableReason(bool $timed = true): ?string
    {
        $required = ['proc_open', 'proc_get_status', 'proc_close', 'stream_select', 'stream_set_blocking'];
        if ($timed && PHP_OS_FAMILY !== 'Windows') {
            $required[] = 'proc_terminate';
        }
        foreach ($required as $function) {
            if (!function_exists($function)) {
                return sprintf('Enable the PHP function %s() to run this command.', $function);
            }
        }

        return null;
    }

    /**
     * Runs a command with separate output and error streams after checking that PHP can manage the process.
     *
     * @param list<string>         $command     - Executable and arguments passed directly to the child.
     * @param string|null          $directory   - Working directory, or null to inherit the current directory.
     * @param string|null          $input       - Data to send on stdin, or null for no input.
     * @param float|null           $timeout     - Maximum seconds to wait, or null for an unlimited run.
     * @param array<string,string> $environment - Environment overrides scoped to this child process.
     *
     * @return Process - Completed process, including nonzero exits that the caller interprets.
     * @throws ExceptionInterface - When PHP cannot launch or monitor the command, or the command times out.
     */
    public static function run(
        array $command,
        ?string $directory = null,
        ?string $input = null,
        ?float $timeout = 60.0,
        array $environment = [],
    ): Process {
        $reason = self::unavailableReason($timeout !== null);
        if ($reason !== null) {
            throw new RuntimeException($reason);
        }

        $process = new Process($command, $directory, env: $environment, input: $input, timeout: $timeout);
        $process->run();

        return $process;
    }
}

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
     * @return string|null - Names the first missing function, or null when all required functions are available.
     */
    public static function unavailableReason(): ?string
    {
        foreach (['proc_open', 'proc_get_status', 'proc_close', 'stream_select', 'stream_set_blocking'] as $function) {
            if (!function_exists($function)) {
                return sprintf('Enable the PHP function %s() to run this command.', $function);
            }
        }

        return null;
    }

    /**
     * @param list<string> $command   - Executable and arguments passed directly to the child.
     * @param string|null  $directory - Working directory, or null to inherit the current directory.
     * @param string|null  $input     - Data to send on stdin, or null for no input.
     * @param float|null   $timeout   - Maximum seconds to wait, or null for an unlimited run.
     *
     * @return Process - Completed process, including nonzero exits that the caller interprets.
     * @throws ExceptionInterface - When PHP cannot launch or monitor the command, or the command times out.
     */
    public static function run(array $command, ?string $directory = null, ?string $input = null, ?float $timeout = 60.0): Process
    {
        $reason = self::unavailableReason();
        if ($reason !== null) {
            throw new RuntimeException($reason);
        }

        $process = new Process($command, $directory, input: $input, timeout: $timeout);
        $process->run();

        return $process;
    }
}

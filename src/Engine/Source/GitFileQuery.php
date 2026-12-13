<?php

declare(strict_types=1);

namespace GruffPhp\Engine\Source;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Runs the Git queries shared by source discovery and check-ignore.
 * When PHP disables functions Symfony Process needs, a temporary file lets the scan keep using Git's ignore rules.
 */
final class GitFileQuery
{
    /** Match the default timeout of Symfony Process. */
    private const TIMEOUT_SECONDS = 60;

    /**
     * An empty string means Git ran successfully and printed nothing.
     *
     * @param string       $projectRoot - Directory in which Git resolves the requested paths.
     * @param list<string> $arguments   - Git subcommand and arguments, passed without a shell.
     *
     * @return string|null - Raw stdout including NUL separators, or null when Git exits unsuccessfully.
     * @throws RuntimeException - If PHP cannot run Git, read its output or finish the query in time.
     */
    public static function run(string $projectRoot, array $arguments): ?string
    {
        $command = ['git', ...$arguments];
        if (function_exists('stream_select') && function_exists('stream_set_blocking') && function_exists('proc_close')) {
            $process = new Process($command, $projectRoot);

            return $process->run() === 0 ? $process->getOutput() : null;
        }

        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'tmpfile'] as $function) {
            if (!function_exists($function)) {
                throw new RuntimeException(sprintf('Git discovery requires the PHP function %s.', $function));
            }
        }

        // A file lets Git finish large listings without filling a pipe or blocking the timeout check.
        $outputFile = tmpfile();
        if ($outputFile === false) {
            throw new RuntimeException('Could not open a temporary file for Git output.');
        }

        $process = proc_open($command, [['null'], $outputFile, ['null']], $pipes, $projectRoot);
        if ($process === false) {
            throw new RuntimeException('Could not start Git for file discovery.');
        }

        try {
            $deadlineNs = hrtime(true) + self::TIMEOUT_SECONDS * 1_000_000_000;
            while (($status = proc_get_status($process))['running']) {
                if (hrtime(true) >= $deadlineNs) {
                    // A partial file list would silently leave files out of the scan.
                    proc_terminate($process, 9);
                    throw new RuntimeException(sprintf('Git discovery timed out after %d seconds.', self::TIMEOUT_SECONDS));
                }
                usleep(1_000);
            }
        } finally {
            if (function_exists('proc_close')) {
                proc_close($process);
            }
        }

        // The final poll gives us Git's exit code even when PHP disables proc_close.
        if ($status['exitcode'] !== 0) {
            return null;
        }

        // Git advanced the shared file descriptor without updating PHP's stream position.
        $output = rewind($outputFile) ? stream_get_contents($outputFile) : false;
        if ($output === false) {
            throw new RuntimeException('Could not read the file list or ignore rules from Git.');
        }

        return $output;
    }
}

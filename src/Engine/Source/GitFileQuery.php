<?php

declare(strict_types=1);

namespace GruffPhp\Engine\Source;

use RuntimeException;
use GruffPhp\Support\Subprocess;

/**
 * Runs the Git queries shared by source discovery and check-ignore.
 * If PHP cannot use Symfony Process pipes, Git can write its output to a temporary file.
 * Both routes need PHP to start and monitor Git. Failure to do so stops discovery.
 */
final class GitFileQuery
{
    /** Match the default timeout of Symfony Process. */
    private const TIMEOUT_SECONDS = 60;

    /**
     * Runs a Git discovery query, preserving the exact output for the caller.
     * An empty string is a successful query with no matches. Only a failed Git exit returns null.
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
        if (Subprocess::unavailableReason() === null) {
            $process = Subprocess::run($command, $projectRoot);

            return $process->isSuccessful() ? $process->getOutput() : null;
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

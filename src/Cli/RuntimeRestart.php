<?php

declare(strict_types=1);

namespace GruffPhp\Cli;

/**
 * Replaces a slowly configured PHP process with one that runs the same command faster.
 *
 * An enabled pcov hooks every function call and about doubles a scan.
 * The setting can only be changed when PHP starts, so the process executes itself again with it off.
 * The process ID, arguments, input and output stay the same. Any doubt leaves the original process running.
 */
final class RuntimeRestart
{
    /**
     * Marks the replacement process, and is removed there so that Infection and other children never see it.
     */
    private const MARKER = 'GRUFF_PHP_RESTARTED';

    /**
     * A caller sets this to 1 to keep the original process, for example to debug gruff-php itself.
     */
    private const OPT_OUT = 'GRUFF_PHP_NO_RESTART';

    /** Restricted hosts can disable any of the operations needed for a safe restart. */
    private const REQUIRED_FUNCTIONS = [
        'ini_get', 'getenv', 'putenv', 'pcntl_exec', 'file_get_contents', 'set_error_handler', 'restore_error_handler', 'extension_loaded', 'realpath',
    ];

    /**
     * Executes the command again when that makes it faster. Returns in the replacement, or when nothing needs to change.
     *
     * @param string $launcher - Absolute path of Gruff's own entry point.
     *
     * @return void - Returns only when this process should run the command.
     */
    public static function whenFaster(string $launcher): void
    {
        // A host can disable any of these. The command then runs as it always did.
        foreach (self::REQUIRED_FUNCTIONS as $function) {
            if (!function_exists($function)) {
                return;
            }
        }

        if (getenv(self::MARKER) !== false) {
            putenv(self::MARKER);
            unset($_SERVER[self::MARKER], $_ENV[self::MARKER]);

            return;
        }

        if (PHP_SAPI !== 'cli' || PHP_OS_FAMILY !== 'Linux' || getenv(self::OPT_OUT) === '1') {
            return;
        }

        // Restarting would execute an administrator's startup script a second time.
        if (!extension_loaded('pcov') || !ini_get('pcov.enabled') || ini_get('auto_prepend_file')) {
            return;
        }

        // A restricted /proc or a refused exec leaves the current command running. Keep those warnings out of JSON.
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            $script = $_SERVER['SCRIPT_FILENAME'] ?? null;
            if (!is_string($script) || $script === '' || !self::isLauncher($script, $launcher)) {
                return;
            }

            $command = file_get_contents('/proc/self/cmdline');
            if (!is_string($command) || !str_ends_with($command, "\0")) {
                return;
            }

            // Keep the caller's -d options last so an explicit pcov setting wins.
            $arguments = array_slice(explode("\0", substr($command, 0, -1)), 1);
            // A hidden or rewritten command line may no longer identify the script to run.
            if (!in_array($script, $arguments, true)) {
                return;
            }
            pcntl_exec(PHP_BINARY, ['-d', 'pcov.enabled=0', ...$arguments], [...getenv(), self::MARKER => '1']);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Restarting a wrapper that includes Gruff would repeat the caller's work.
     *
     * @param string $script - Script PHP started.
     * @param string $launcher - Gruff entry point that requested the restart.
     *
     * @return bool - True for a direct launch or the proxy Composer installs in its bin directory.
     */
    private static function isLauncher(string $script, string $launcher): bool
    {
        $scriptPath = realpath($script);
        $proxyDirectory = $GLOBALS['_composer_bin_dir'] ?? null;

        return $scriptPath === $launcher || (is_string($proxyDirectory) && is_string($GLOBALS['_composer_autoload_path'] ?? null)
            && $scriptPath === $proxyDirectory . '/gruff-php');
    }
}

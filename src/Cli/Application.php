<?php

declare(strict_types=1);

namespace GruffPhp\Cli;

use GruffPhp\Cli\Command\AnalyseCommand;
use GruffPhp\Cli\Command\CheckIgnoreCommand;
use GruffPhp\Cli\Dashboard\DashboardCommand;
use GruffPhp\Cli\Command\HookCommand;
use GruffPhp\Cli\Command\InitCommand;
use GruffPhp\Cli\Command\MigrateConfigCommand;
use GruffPhp\Cli\Command\ListRulesCommand;
use GruffPhp\Cli\Command\ReportCommand;
use GruffPhp\Cli\Command\SummaryCommand;
use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\Console\Exception\RuntimeException as ConsoleRuntimeException;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Registers the gruff-php commands with Symfony Console.
 * Maps Console exceptions to exit code 2 so scripts can recognise command-line errors.
 */
final class Application extends SymfonyApplication
{
    /**
     * Console application name shown by Symfony and printed on report headers.
     */
    public const NAME = 'gruff-php';

    /**
     * Version shown by --version and recorded in analysis reports.
     */
    public const VERSION = '0.8.0';

    /**
     * Registers the Gruff commands available through the gruff-php entry point.
     */
    public function __construct()
    {
        parent::__construct(self::NAME, self::VERSION);

        $this->addCommands([
            new AnalyseCommand(),
            new CheckIgnoreCommand(),
            new DashboardCommand(),
            new HookCommand(),
            new InitCommand(),
            new MigrateConfigCommand(),
            new ListRulesCommand(),
            new ReportCommand(),
            new SummaryCommand(),
        ]);
    }

    /**
     * When proc_close is disabled, fill in missing terminal dimensions with Symfony's defaults.
     *
     * @param InputInterface|null  $input  - Command input, defaulting to the CLI arguments.
     * @param OutputInterface|null $output - Command output, defaulting to the console.
     *
     * @return int - Command exit code when automatic exit is disabled.
     */
    public function run(?InputInterface $input = null, ?OutputInterface $output = null): int
    {
        // Even --version can fail at startup if Symfony launches a terminal probe it cannot close.
        if (!function_exists('proc_close') && function_exists('putenv')) {
            foreach (['COLUMNS' => 80, 'LINES' => 50] as $name => $defaultSize) {
                if (getenv($name) === false) {
                    putenv($name . '=' . $defaultSize);
                }
            }
        }

        if ($input === null) {
            $argv = $_SERVER['argv'] ?? [];
            $tokens = is_array($argv) ? array_values(array_filter($argv, is_string(...))) : [];
            $input = self::cliInput($tokens);
        }
        return parent::run($input, $output);
    }

    /**
     * Lists the Gruff commands for a bare --help, and keeps Symfony's error message and the original exception when a command or option is invalid.
     *
     * @param InputInterface $input - Command line passed to Symfony for command selection and execution.
     * @param OutputInterface $output - Destination passed to Symfony for command output.
     *
     * @return int - Exit code returned by Symfony when no Console exception escapes.
     * @throws ConsoleRuntimeException - When a Console exception escapes command selection or execution.
     */
    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        // Symfony answers a bare --help with help for its own list command, which names no Gruff command. Print the command list itself.
        if ($this->getCommandName($input) === null
            && $input->hasParameterOption(['--help', '-h'], true)
            && !$input->hasParameterOption(['--version', '-V'], true)) {
            $input = new ArrayInput(['command' => 'list']);
        }

        try {
            return parent::doRun($input, $output);
        } catch (ConsoleException $usageError) {
            throw new ConsoleRuntimeException($usageError->getMessage(), 2, $usageError);
        }
    }

    /**
     * Bind the stdin patch and preserve consecutive scan operands before Symfony parses optional flag values.
     *
     * @param list<string> $tokens - Raw argv including the executable name.
     * @return ArgvInput - Console input with scan targets in their original order.
     */
    private static function cliInput(array $tokens): ArgvInput
    {
        for ($index = 1; isset($tokens[$index]) && $tokens[$index] !== '--'; $index++) {
            $next = $tokens[$index + 1] ?? null;
            if ($tokens[$index] === '--diff' && $next === '-') {
                array_splice($tokens, $index, 2, ['--diff=-']);
                continue;
            }
            if ($tokens[$index] !== '--generate-baseline' || $next === null || str_starts_with($next, '-')) {
                continue;
            }
            if (!AnalyseCommand::isBaselineScanOperand($next)) {
                continue;
            }
            while (isset($tokens[$index + 1]) && !str_starts_with($tokens[$index + 1], '-')) {
                $tokens[$index] = $tokens[$index + 1];
                $index++;
            }
            $tokens[$index] = '--generate-baseline';
        }
        return new ArgvInput(array_values($tokens));
    }
}

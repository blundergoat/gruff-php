<?php

/**
 * Runs the gruff-php command line as if the machine offered a given number of processors.
 *
 * Usage: php analyse-with-processor-count.php <processors> analyse [arguments...]
 * Tests use this entry point to compare single-process and parallel scans without depending on the test host's processor count.
 */

declare(strict_types=1);

use GruffPhp\Cli\Application;
use GruffPhp\Cli\Command\AnalyseCommand;
use GruffPhp\Cli\Command\ScanWorkerPolicy;
use Symfony\Component\Console\Input\ArgvInput;

require __DIR__ . '/../../vendor/autoload.php';

$application = new Application();
// A command registered under a name already in use replaces the first one.
$application->addCommands([new AnalyseCommand(new ScanWorkerPolicy(availableProcessors: (int)($argv[1] ?? 1)))]);

exit($application->run(new ArgvInput([$argv[0] ?? 'gruff-php', ...array_slice($argv, 2)])));

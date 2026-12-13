<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Command;

use GruffPhp\Cli\Command\ScanWorkerPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers how many worker processes a scan may use for a given machine and file count.
 * Checks the cap of eight, the limit of one worker per file, and single-process decisions for supplied machine facts.
 */
final class ScanWorkerPolicyTest extends TestCase
{
    /**
     * Verify the worker count for one combination of machine facts and file count.
     *
     * @param int    $expected   - Worker count the policy must return.
     * @param int    $processors - Processors available to the process.
     * @param string $osFamily   - Operating-system family, as PHP_OS_FAMILY names it.
     * @param bool   $canFork    - Whether the process-control functions exist.
     * @param int    $fileCount  - Files the scan will analyse.
     *
     * @return void - Asserts the worker count for the given case.
     */
    #[DataProvider('workerCountProvider')]
    public function testWorkerCountFollowsTheMachineAndTheFileCount(int $expected, int $processors, string $osFamily, bool $canFork, int $fileCount): void
    {
        $scanWorkerPolicy = new ScanWorkerPolicy($processors, $osFamily, $canFork);

        self::assertSame($expected, $scanWorkerPolicy->workerCount($fileCount));
    }

    /**
     * Supplies the machine facts, file count and expected worker count for each policy case.
     *
     * @return array<string, array{int, int, string, bool, int}> - Expected count, processors, OS family, fork support and file count, by case name.
     */
    public static function workerCountProvider(): array
    {
        return [
            'one worker per processor' => [4, 4, 'Linux', true, 10],
            'never more than eight workers' => [8, 24, 'Linux', true, 5000],
            'never more workers than files' => [3, 4, 'Linux', true, 3],
            'a one-file scan stays in one process' => [1, 4, 'Linux', true, 1],
            'an empty scan stays in one process' => [1, 4, 'Linux', true, 0],
            'one processor stays in one process' => [1, 1, 'Linux', true, 10],
            'macOS stays in one process' => [1, 4, 'Darwin', true, 10],
            'Windows stays in one process' => [1, 4, 'Windows', true, 10],
            'a build without pcntl stays in one process' => [1, 4, 'Linux', false, 10],
        ];
    }
}

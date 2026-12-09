<?php

declare(strict_types=1);

namespace GruffPhp\Cli\Command\Runtime;

use GruffPhp\Rules\Shared\RuleRunnerObserver;

/**
 * Keeps the timed rule calls a scan worker makes for one file.
 *
 * A worker process cannot reach the parent's observer, so it records each call here and sends the list with
 * the file's findings. The parent then passes every call to its own observer, as if it had run the rules itself.
 */
final class RuleCallRecorder implements RuleRunnerObserver
{
    /** @var list<array{0: string, 1: int}> - Rule ID and elapsed nanoseconds of each call, in call order. */
    private array $calls = [];

    /**
     * Records one timed rule call.
     *
     * @param string $ruleId     - Rule identifier as declared in the rule's RuleDefinition.
     * @param int    $durationNs - Elapsed nanoseconds for the observed rule operation.
     *
     * @return void - Appends the call to the list.
     */
    public function onRuleExecuted(string $ruleId, int $durationNs): void
    {
        $this->calls[] = [$ruleId, $durationNs];
    }

    /**
     * Returns the recorded calls for sending to the parent process.
     *
     * @return list<array{0: string, 1: int}> - Rule ID and elapsed nanoseconds of each call, in call order; empty before any call.
     */
    public function calls(): array
    {
        return $this->calls;
    }
}

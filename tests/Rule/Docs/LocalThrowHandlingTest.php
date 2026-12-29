<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Rule\Docs;

use GruffPhp\Rules\Docs\MissingPhpdocRule;
use GruffPhp\Rules\Docs\MissingThrowsTagRule;

/** Checks that the two public documentation rules agree about locally handled failures. */
final class LocalThrowHandlingTest extends DocsRuleTestCase
{
    /**
     * Compares missing tag warnings on documented functions with the advice for functions that lack a docblock.
     *
     * @return void - Both rules should mention throws only when the caller may have to handle them.
     */
    public function testLocalHandlersProtectOnlyTheirTryBody(): void
    {
        $source = <<<'PHP'
            <?php
            namespace Shop;
            use InvalidArgumentException as EmptyOrder;
            /** Use the default for an empty order. */
            function handled() {
                try { throw new EmptyOrder(); } catch (\InvalidArgumentException|\TypeError $e) { return 0; }
            }
            /** Reject invalid orders. */
            function narrow() {
                try { throw new \Error(); } catch (\Exception $e) { return 0; }
            }
            /** Skip orders that this shop rejects. */
            function projectException() {
                try { throw new OrderRejected(); } catch (\Exception $e) { return 0; }
            }
            /** Reject broken price rules. */
            function projectError() {
                try { throw new PriceRuleError(); } catch (\Exception $e) { return 0; }
            }
            /** Let the caller choose a fallback. */
            function rethrow() {
                try { throw new EmptyOrder(); } catch (\Exception $e) { throw $e; }
            }
            /** Report failed cleanup. */
            function cleanup() {
                try { throw new EmptyOrder(); } catch (\Throwable $e) {} finally { throw new EmptyOrder(); }
            }
            /** Recover from the inner handler too. */
            function nested() {
                try {
                    try { throw new EmptyOrder(); } catch (EmptyOrder $e) { throw $e; }
                } catch (\Throwable $e) { return 0; }
            }
            function recovered() {
                try { throw new EmptyOrder(); } catch (\Exception $e) { return 0; }
            }
            function unknown($failure) {
                try { throw $failure; } catch (EmptyOrder $e) { return 0; }
            }
            PHP;

        $throws = $this->analyseSourceRule($source, MissingThrowsTagRule::ID);
        self::assertSame(['narrow()', 'projectError()', 'rethrow()', 'cleanup()'], array_column($throws, 'symbol'));
        $advice = $this->analyseSourceRule($source, MissingPhpdocRule::ID);
        self::assertSame(['recovered()', 'unknown()'], array_column($advice, 'symbol'));
        self::assertStringNotContainsString('when it throws', $advice[0]->message);
        self::assertStringContainsString('when it throws', $advice[1]->message);
    }
}

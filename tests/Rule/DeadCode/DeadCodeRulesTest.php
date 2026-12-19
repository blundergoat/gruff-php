<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Rule\DeadCode;

use GruffPhp\Engine\Config\ConfigLoader;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Rules\DeadCode\UnusedPrivateConstantRule;
use GruffPhp\Rules\DeadCode\UnusedPrivateMethodRule;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Engine\Source\SourceFile;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/**
 * Checks private-method and private-constant findings across class, trait and enum fixtures.
 * Covers used members, excluded visibility and conservative handling of dynamic dispatch.
 * Uses fixture configuration to enable private-method analysis in the default registry.
 */
final class DeadCodeRulesTest extends TestCase
{
    /**
     * Sales and Stock both declare Totals. Reads and calls in Order should clear warnings only for Sales.
     *
     * @return void - Checks that the same warnings remain in both scan orders and that omitting the consumer restores the warnings.
     */
    public function testTraitMembersRequireAResolvedConsumerInTheScannedFiles(): void
    {
        $traitsPath   = tempnam(sys_get_temp_dir(), 'gruff-traits-');
        $consumerPath = tempnam(sys_get_temp_dir(), 'gruff-consumer-');
        self::assertIsString($traitsPath);
        self::assertIsString($consumerPath);

        try {
            file_put_contents($traitsPath, <<<'PHP'
                <?php
                namespace Sales;
                trait Totals {
                    private const LIMIT = 5;
                    private function total(): int { return 1; }
                    private function discount(): int { return 0; }
                }
                namespace Stock;
                trait Totals {
                    private const LIMIT = 10;
                    private function total(): int { return 2; }
                }
                PHP);
            file_put_contents($consumerPath, <<<'PHP'
                <?php
                namespace Checkout;
                use Sales\Totals as OrderTotals;
                class Order {
                    use OrderTotals;
                    public function amount(): int { return min(self::LIMIT, $this->TOTAL()) - $this->discount(); }
                    private function discount(): int { return 3; }
                }
                class Warehouse {
                    use \Stock\Totals;
                    public function amount(Order $order): int { return $order->total() + Other::LIMIT; }
                }
                PHP);
            $traits   = $this->parser->parse(new SourceFile($traitsPath, 'Totals.php', SourceFile::TYPE_PHP));
            $order    = $this->parser->parse(new SourceFile($consumerPath, 'Order.php', SourceFile::TYPE_PHP));
            $registry = RuleRegistry::defaults();
            $root     = __DIR__ . '/../../..';
            $config   = (new ConfigLoader($root))->load('tests/Fixtures/Config/enable-default-off-rules.yaml', $registry);
            $context  = new RuleContext($root, $config);

            foreach ([[$traits, $order], [$order, $traits], [$traits]] as $units) {
                $findings = array_filter($registry->analyse($units, $context), static fn ($finding) =>
                    in_array($finding->ruleId, [UnusedPrivateConstantRule::ID, UnusedPrivateMethodRule::ID], true));
                // Order overrides discount(). Warehouse calls a method on Order and reads a constant from Other, leaving Stock's members unused.
                $expected = ['Totals::discount()', 'Totals::LIMIT', 'Totals::total()'];
                if (count($units) === 1) {
                    $expected = ['Totals::LIMIT', 'Totals::total()', ...$expected];
                }
                self::assertSame($expected, array_column($findings, 'symbol'));
            }
        } finally {
            unlink($traitsPath);
            unlink($consumerPath);
        }
    }

    /**
     * Computed lookups must leave known reads such as `$this::STEP` intact across files.
     * The numeric method name becomes an integer array key and must not hide the remaining trait references.
     *
     * @return void - Only the trait members with no matching literal read or call remain in the report.
     */
    public function testComputedLookupsPreserveKnownTraitReferences(): void
    {
        $trait = <<<'PHP'
            <?php
            trait Totals {
                private const MIN = 1;
                private const MAX = 100;
                private const STEP = 2;
                private const UNUSED = 0;
                private function total(): int { return 5; }
                private static function roundTotal(int $value): int { return $value; }
                private function unused(): void {}
            }
            PHP;
        $consumer = <<<'PHP'
            <?php
            class Order {
                use Totals;
                private function hook(): void {}
                public function amount(string $method, string $name): int {
                    if ($method !== '') { $this->{$method}(); }
                    $this->{'123'}();
                    $min = constant('self::MIN') + $this::STEP;
                    $limit = constant($name);
                    $max = constant('self::MAX');
                    $round = [__CLASS__, 'roundTotal'];
                    return $round(max($min, min($limit, $max, $this->total())));
                }
            }
            PHP;

        $units = [];
        foreach (['Totals.php' => $trait, 'Order.php' => $consumer] as $path => $source) {
            $units[] = $this->parser->parse(new SourceFile('data://text/plain;base64,' . base64_encode($source), $path));
        }
        $registry = RuleRegistry::defaults();
        $root     = __DIR__ . '/../../..';
        $config   = (new ConfigLoader($root))->load('tests/Fixtures/Config/enable-default-off-rules.yaml', $registry);
        $findings = array_filter($registry->analyse($units, new RuleContext($root, $config)), static fn ($finding) =>
            in_array($finding->ruleId, [UnusedPrivateConstantRule::ID, UnusedPrivateMethodRule::ID], true));

        self::assertSame(['Totals::UNUSED', 'Totals::unused()'], array_column($findings, 'symbol'));
    }

    /**
     * Inline parsers can supply class nodes before the name resolver has assigned a qualified name.
     *
     * @return void - A foreign call leaves the local method unused even when the owner has no resolved name.
     */
    public function testPrivateCallsWithoutNameResolution(): void
    {
        $source = <<<'PHP'
            <?php
            class Order {
                private function total(): int { return 1; }
                public function compare(Invoice $other): int { return $other->total(); }
            }
            PHP;
        $parser     = (new ParserFactory())->createForNewestSupportedVersion();
        $statements = array_values($parser->parse($source) ?? []);
        $unit       = new AnalysisUnit(new SourceFile(__FILE__, 'Order.php'), $source, $statements, array_values($parser->getTokens()), []);
        $root       = __DIR__ . '/../../..';
        $config     = (new ConfigLoader($root))->load('tests/Fixtures/Config/enable-default-off-rules.yaml', RuleRegistry::defaults());
        $findings   = (new UnusedPrivateMethodRule())->analyse($unit, new RuleContext($root, $config));

        self::assertSame(['Order::total()'], array_column($findings, 'symbol'));
    }

    /**
     * Checks that private constants read through same-file traits, including an aliased trait that uses another trait, count as used.
     * A class using a trait from another file gets no unused-constant findings, even with that file in the same scan.
     *
     * @return void - Asserts Page::UNUSED is the only unused private constant reported.
     */
    public function testOnlySameFileTraitsResolvePrivateConstantReads(): void
    {
        $ownerPath = tempnam(sys_get_temp_dir(), 'gruff-owner-');
        $traitPath = tempnam(sys_get_temp_dir(), 'gruff-trait-');
        self::assertIsString($ownerPath);
        self::assertIsString($traitPath);

        try {
            file_put_contents($ownerPath, <<<'PHP'
<?php
namespace Fixture\Page;
use Fixture\Limits\ReadLimits as ReadPageLimits;
use Fixture\Limits\ExternalLimits;
final class Page
{
    use ReadPageLimits;
    private const LIMIT = 10;
    private const MAX = 20;
    private const NAMED = 25;
    private const UNUSED = 30;
}

final class ExternalPage
{
    use ExternalLimits;
    private const LIMIT = 10;
    private const UNUSED = 30;
}

namespace Fixture\Limits;
trait ReadLimits
{
    use ReadMax;
    public function minimum(): int { return self::LIMIT; }
}
trait ReadMax
{
    public function maximum(): int { return static::MAX; }
    public function named(): int { return \Fixture\Page\Page::NAMED; }
    public function className(): string { return self::class; }
}
PHP);
            file_put_contents($traitPath, <<<'PHP'
<?php
namespace Fixture\Limits;
trait ExternalLimits
{
    public function minimum(): int { return self::LIMIT; }
}
PHP);
            $owner    = $this->parser->parse(new SourceFile($ownerPath, 'Page.php', SourceFile::TYPE_PHP));
            $trait    = $this->parser->parse(new SourceFile($traitPath, 'ReadLimits.php', SourceFile::TYPE_PHP));
            $registry = RuleRegistry::defaults();
            $config   = \GruffPhp\Engine\Config\AnalysisConfig::fromRegistry($registry);
            $context  = new RuleContext(__DIR__ . '/../../..', $config);

            $findings  = $registry->analyse([$owner, $trait], $context);
            $constants = array_values(array_filter($findings, static fn($finding) => $finding->ruleId === UnusedPrivateConstantRule::ID));
            self::assertSame(['Page::UNUSED'], array_column($constants, 'symbol'));
        } finally {
            unlink($ownerPath);
            unlink($traitPath);
        }
    }

    /** Parser used to load fixture files. */
    private PhpFileParser $parser;

    /**
     * Create the parser used by the fixture analysis helpers.
     *
     * @return void - Stores a fresh parser for each test.
     */
    protected function setUp(): void
    {
        $this->parser = new PhpFileParser();
    }

    /**
     * Verify unused private methods detected.
     *
     * @return void - Asserts that exactly the two expected unused private methods are reported.
     */
    public function testUnusedPrivateMethodsDetected(): void
    {
        $findings = $this->analyseRule('unused-private-method.php', UnusedPrivateMethodRule::ID);

        self::assertCount(2, $findings);

        $symbols = array_map(static fn($finding) => $finding->symbol, $findings);
        self::assertContains('UnusedPrivateMethodFixture::unusedPrivate()', $symbols);
        self::assertContains('UnusedPrivateMethodFixture::alsoUnused()', $symbols);
    }

    /**
     * Exercises typed peer calls alongside foreign, untyped and shadowed receivers.
     *
     * @return void - Only methods without a possible same-class call are reported.
     */
    public function testPrivateCallsThroughTypedPeers(): void
    {
        $unit     = $this->parseFixture('typed-private-peers.php.fixture');
        $config   = (new ConfigLoader(__DIR__ . '/../../..'))->load('tests/Fixtures/Config/enable-default-off-rules.yaml', RuleRegistry::defaults());
        $findings = (new UnusedPrivateMethodRule())->analyse($unit, new RuleContext(__DIR__ . '/../../..', $config));

        self::assertSame(
            ['Money::foreignOnly()', 'Money::unknownOnly()', 'Money::unused()'],
            array_column($findings, 'symbol'),
        );
    }

    /**
     * Verify used private method not flagged.
     *
     * @return void - Asserts that the expected directly called and callable-referenced methods are absent from findings.
     */
    public function testUsedPrivateMethodNotFlagged(): void
    {
        $findings = $this->analyseRule('unused-private-method.php', UnusedPrivateMethodRule::ID);

        $symbols = array_map(static fn($finding) => $finding->symbol, $findings);
        self::assertNotContains('UnusedPrivateMethodFixture::usedPrivate()', $symbols);
        self::assertNotContains('UnusedPrivateMethodFixture::comparePromptRowsByLabel()', $symbols);
        self::assertNotContains('UnusedPrivateMethodFixture::comparePromptRowsByScore()', $symbols);
        self::assertNotContains('UnusedPrivateMethodFixture::comparePromptRowsByType()', $symbols);
        self::assertNotContains('UnusedPrivateMethodFixture::normalisePromptRow()', $symbols);
        self::assertNotContains('UnusedPrivateMethodFixture::formatPromptRow()', $symbols);
    }

    /**
     * Check that computed same-class dispatch suppresses private-method findings in that scope.
     * Literal names and foreign receivers leave unrelated unused methods reportable.
     *
     * @return void - Asserts the expected reported and suppressed symbols and exactly four findings.
     */
    public function testDynamicPrivateDispatchSuppressesOnlyItsOwnClassLike(): void
    {
        $findings = $this->analyseRule('dynamic-private-dispatch.php', UnusedPrivateMethodRule::ID);

        $symbols = array_map(static fn($finding) => $finding->symbol, $findings);
        // Computed $this->{$m}(), static::{$hook}(), and [$this, $method] each suppress their own class-like.
        self::assertNotContains('EventRouter::handleCreated()', $symbols);
        self::assertNotContains('EventRouter::handleDeleted()', $symbols);
        self::assertNotContains('HooksTrait::bootHook()', $symbols);
        self::assertNotContains('CallableMapRouter::mappedHandler()', $symbols);
        self::assertContains('AssociativeCallbackMetadataRouter::unusedMetadataHelper()', $symbols);
        self::assertNotContains('ReorderedCallableMapRouter::possibleTarget()', $symbols);
        // A string-literal dynamic name resolves precisely, so siblings still report...
        self::assertNotContains('LiteralDynamicCaller::invokeExact()', $symbols);
        self::assertContains('LiteralDynamicCaller::stillUnused()', $symbols);
        // A foreign receiver leaves its caller's unused method reportable; the enum's literal call leaves its unused sibling reportable.
        self::assertContains('ForeignDispatcher::neverCalled()', $symbols);
        self::assertNotContains('Signal::labelFor()', $symbols);
        self::assertContains('Signal::unusedInEnum()', $symbols);
        self::assertCount(4, $findings);
    }

    /**
     * Verify the fixture's private constructor is absent from private-method findings.
     *
     * @return void - Asserts that UnusedPrivateMethodFixture::__construct() is not reported.
     */
    public function testMagicMethodsExcluded(): void
    {
        $findings = $this->analyseRule('unused-private-method.php', UnusedPrivateMethodRule::ID);

        $symbols = array_map(static fn($finding) => $finding->symbol, $findings);
        self::assertNotContains('UnusedPrivateMethodFixture::__construct()', $symbols);
    }

    /**
     * Verify the protected fixture method is absent from private-method findings.
     *
     * @return void - Asserts that UnusedPrivateMethodFixture::protectedMethod() is not reported.
     */
    public function testProtectedMethodNotChecked(): void
    {
        $findings = $this->analyseRule('unused-private-method.php', UnusedPrivateMethodRule::ID);

        $symbols = array_map(static fn($finding) => $finding->symbol, $findings);
        self::assertNotContains('UnusedPrivateMethodFixture::protectedMethod()', $symbols);
    }

    /**
     * Verify unused private constants detected across class, trait, and enum scopes.
     *
     * @return void - Asserts that exactly the expected class, trait and enum constants are reported.
     */
    public function testUnusedPrivateConstantsDetected(): void
    {
        $findings = $this->analyseRule('unused-private-constant.php', UnusedPrivateConstantRule::ID);

        self::assertCount(3, $findings);

        $symbols = array_map(static fn($finding) => $finding->symbol, $findings);
        self::assertContains('UnusedPrivateConstantFixture::UNUSED', $symbols);
        self::assertContains('PrivateConstantTraitFixture::UNUSED_TRAIT', $symbols);
        self::assertContains('PrivateConstantEnumFixture::UNUSED_ENUM', $symbols);
    }

    /**
     * Verify literal private constant reads are not flagged.
     *
     * @return void - Asserts that constants referenced by literal reads and defaults are absent from findings.
     */
    public function testUsedPrivateConstantsNotFlagged(): void
    {
        $findings = $this->analyseRule('unused-private-constant.php', UnusedPrivateConstantRule::ID);

        $symbols = array_map(static fn($finding) => $finding->symbol, $findings);
        self::assertNotContains('UnusedPrivateConstantFixture::USED_BY_SELF', $symbols);
        self::assertNotContains('UnusedPrivateConstantFixture::USED_BY_STATIC', $symbols);
        self::assertNotContains('UnusedPrivateConstantFixture::USED_BY_THIS', $symbols);
        self::assertNotContains('UnusedPrivateConstantFixture::USED_BY_OWN_NAME', $symbols);
        self::assertNotContains('UnusedPrivateConstantFixture::USED_IN_DEFAULT', $symbols);
        self::assertNotContains('UnusedPrivateConstantFixture::USED_IN_ARRAY_DEFAULT', $symbols);
        self::assertNotContains('PrivateConstantTraitFixture::USED_TRAIT', $symbols);
        self::assertNotContains('PrivateConstantEnumFixture::USED_ENUM', $symbols);
    }

    /**
     * Verify non-private constants and dynamic-name scopes are not flagged.
     *
     * @return void - Asserts that the listed non-private, inherited and dynamically addressed constants are absent.
     */
    public function testNonPrivateAndDynamicConstantsNotFlagged(): void
    {
        $findings = $this->analyseRule('unused-private-constant.php', UnusedPrivateConstantRule::ID);

        $symbols = array_map(static fn($finding) => $finding->symbol, $findings);
        self::assertNotContains('UnusedPrivateConstantFixture::PROTECTED_CONSTANT', $symbols);
        self::assertNotContains('UnusedPrivateConstantFixture::PUBLIC_CONSTANT', $symbols);
        self::assertNotContains('DynamicPrivateConstantFixture::MAYBE_DYNAMIC', $symbols);
        self::assertNotContains('InheritedConstantParentFixture::INHERITED_PROTECTED', $symbols);
        self::assertNotContains('InheritedConstantParentFixture::INHERITED_PUBLIC', $symbols);
    }

    /**
     * Checks that `constant()` lookups and classes using a trait keep the private constants they read out of the findings.
     * A computed lookup name or a dynamic fetch in a class using the trait withholds every finding for that declaration.
     *
     * @return void - Asserts Direct::DEAD and Capped::SPARE are the only unused private constants reported.
     */
    public function testConstantLookupsAndTraitUsersKeepPrivateConstantsLive(): void
    {
        $symbols = $this->unusedPrivateConstants(<<<'PHP'
<?php
namespace Fixture\Lookup;
final class Limits
{
    private const MAX = 10;
    private const SPARE = 11;
    public function byName(string $name): int { return constant(self::class . '::' . $name); }
}

final class Direct
{
    private const LIMIT = 5;
    private const NAMED = 6;
    private const LATE = 8;
    private const DEAD = 7;
    public function limit(): int { return constant('\Fixture\Lookup\Direct::LIMIT') + constant('self::NAMED') + \constant('static::LATE'); }
    public function other(): string { return strtoupper(constant('PHP_VERSION')) . constant('Fixture\Lookup\Limits::DEAD'); }
}

trait Capped
{
    private const CAP = 3;
    private const DEPTH = 4;
    private const SPARE = 5;
}
trait Framed
{
    use Capped;
}
final class Page
{
    use Capped;
    public function cap(): int { return self::CAP; }
}
final class Sheet
{
    use Framed;
    public function depth(): int { return static::DEPTH; }
}

trait Tagged
{
    private const TAG = 'tag';
}
final class Label
{
    use Tagged;
    public function value(string $name): string { return self::{$name}; }
}
PHP);

        self::assertSame(['Direct::DEAD', 'Capped::SPARE'], $symbols);
    }

    /**
     * Checks the shapes where a read is easy to credit to the wrong owner or to miss: an imported function name, a nested class,
     * another object of the same class, traits that use each other, a trait from another file, and a trait declared twice.
     *
     * @return void - Asserts the four dead constants are reported and no constant that PHP can read is.
     */
    public function testPrivateConstantReadsAreCreditedToTheScopeThatMakesThem(): void
    {
        $symbols = $this->unusedPrivateConstants(<<<'PHP'
<?php
namespace Fixture\Shapes;
use function constant as fetch;
use function strtoupper as constant;
final class Imported
{
    private const READ = 1;
    private const DEAD = 2;
    public function read(): int { return fetch('self::READ') + fetch('self::dead'); }
    public function shout(string $word): string { return constant($word); }
}
final class Outer
{
    private const MAX = 1;
    public function make(): object
    {
        return new class {
            private const MAX = 2;
            public function max(): int { return self::MAX + \constant('self::MAX'); }
        };
    }
}
final class Peer
{
    private const LIMIT = 3;
    private const SPARE = 4;
    public function same(self $other): bool { return $other::LIMIT === 3; }
}
final class Holder
{
    private const KEPT = 5;
    public static function read(string $key): mixed { $owner = self::class; return $owner::{$key}; }
}
trait LoopA { use LoopB; private const LOOP_DEAD = 7; }
trait LoopB { use LoopA; }
trait Local { private const HIDDEN = 8; }
final class Blend { use Local; use \Elsewhere\Thing; }
PHP);

        self::assertSame(['Imported::DEAD', 'Outer::MAX', 'Peer::SPARE', 'LoopA::LOOP_DEAD'], $symbols);

        // Either declaration of Middle may be the live one, so Page may read Base::CAP through it.
        self::assertSame([], $this->unusedPrivateConstants(<<<'PHP'
<?php
namespace Fixture\Twice;
trait Base { private const CAP = 6; }
if (PHP_VERSION_ID > 0) { trait Middle { use Base; } } else { trait Middle {} }
final class Page
{
    use Middle;
    public function cap(): int { return self::CAP; }
}
PHP));
    }

    /**
     * Verify the clean fixture has no private-method or private-constant findings.
     *
     * @return void - Asserts that combining the two selected rules' findings yields an empty list.
     */
    public function testCleanFileHasNoDeadCodeFindings(): void
    {
        $findings = array_merge(
            $this->analyseRule('clean.php', UnusedPrivateMethodRule::ID),
            $this->analyseRule('clean.php', UnusedPrivateConstantRule::ID),
        );

        self::assertSame([], $findings);
    }

    /**
     * Run the default rules over one inline source and list the private constants reported as unused.
     *
     * @param string $source - PHP source, read by the production parser so names resolve as they do in a scan.
     *
     * @return list<string> - Reported symbols in finding order; empty when none are reported.
     */
    private function unusedPrivateConstants(string $source): array
    {
        $path = tempnam(sys_get_temp_dir(), 'gruff-constants-');
        self::assertIsString($path);

        try {
            file_put_contents($path, $source);
            $unit     = $this->parser->parse(new SourceFile($path, 'Constants.php', SourceFile::TYPE_PHP));
            $registry = RuleRegistry::defaults();
            $context  = new RuleContext(__DIR__ . '/../../..', \GruffPhp\Engine\Config\AnalysisConfig::fromRegistry($registry));
            $findings = array_filter($registry->analyse([$unit], $context), static fn($finding) => $finding->ruleId === UnusedPrivateConstantRule::ID);

            return array_values(array_map(static fn($finding): string => (string) $finding->symbol, $findings));
        } finally {
            unlink($path);
        }
    }

    /**
     * Analyse dead-code fixtures and return findings for assertions.
     *
     * @param string $fixture - Fixture filename under tests/Fixtures/DeadCode.
     * @param string $ruleId  - Rule ID whose findings are retained after configured registry analysis.
     *
     * @return list<\GruffPhp\Results\Finding\Finding> - Reindexed findings for the selected rule; empty when none are reported.
     */
    private function analyseRule(string $fixture, string $ruleId): array
    {
        $unit     = $this->parseFixture($fixture);
        $registry = RuleRegistry::defaults();
        // dead-code.unused-private-method ships off by default (ADR-034); its tests enable it as a project would.
        $config   = (new ConfigLoader(__DIR__ . '/../../..'))->load('tests/Fixtures/Config/enable-default-off-rules.yaml', $registry);
        $findings = $registry->analyse([$unit], new RuleContext(__DIR__ . '/../../..', $config));

        return array_values(array_filter($findings, static fn($finding) => $finding->ruleId === $ruleId));
    }

    /**
     * Parse the named fixture into an analysis unit.
     *
     * @param string $filename - Fixture filename under tests/Fixtures/DeadCode.
     *
     * @return \GruffPhp\Engine\Parser\AnalysisUnit - parsed fixture carrying the repo-relative display path the rules report findings against
     */
    private function parseFixture(string $filename): \GruffPhp\Engine\Parser\AnalysisUnit
    {
        $path = __DIR__ . '/../../Fixtures/DeadCode/' . $filename;

        return $this->parser->parse(new SourceFile($path, 'tests/Fixtures/DeadCode/' . $filename));
    }
}

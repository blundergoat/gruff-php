<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Rule\Complexity;

use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Config\RuleSettings;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Rules\Complexity\CognitiveComplexityRule;
use GruffPhp\Rules\Complexity\CyclomaticComplexityRule;
use GruffPhp\Rules\Complexity\HalsteadVolumeRule;
use GruffPhp\Rules\Complexity\MaintainabilityIndexRule;
use GruffPhp\Rules\Complexity\NestingDepthRule;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Engine\Source\SourceFile;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/**
 * Checks complexity findings from the default registry on complex and simple fixtures.
 * Checks selected rules fire together and all finding fingerprints are distinct.
 * Compares complexity finding counts after tightening configured thresholds.
 */
final class ComplexityIntegrationTest extends TestCase
{
    /**
     * Verify complex fixture triggers multiple complexity rules.
     *
     * @return void - Asserts cyclomatic, cognitive and nesting rule IDs are present and all finding fingerprints are unique.
     */
    public function testComplexFixtureTriggersMultipleComplexityRules(): void
    {
        $phpFileParser = new PhpFileParser();
        $unit          = $phpFileParser->parse(new SourceFile(
            __DIR__ . '/../../Fixtures/Complexity/cyclomatic.php',
            'tests/Fixtures/Complexity/cyclomatic.php',
        ));

        $registry = RuleRegistry::defaults();
        $config   = AnalysisConfig::fromRegistry($registry)
            ->withRuleSettings(CyclomaticComplexityRule::ID, new RuleSettings(true, ['warning' => 3, 'error' => 20]))
            ->withRuleSettings(CognitiveComplexityRule::ID, new RuleSettings(true, ['warning' => 2, 'error' => 30]))
            ->withRuleSettings(NestingDepthRule::ID, new RuleSettings(true, ['warning' => 1, 'error' => 6]))
            ->withRuleSettings(HalsteadVolumeRule::ID, new RuleSettings(true, ['warning' => 30, 'error' => 2000]))
            ->withRuleSettings(MaintainabilityIndexRule::ID, new RuleSettings(true, ['warning' => 70, 'error' => 40]));

        $findings = $registry->analyse([$unit], new RuleContext(__DIR__ . '/../../..', $config));

        $ruleIds = array_unique(array_map(static fn ($finding): string => $finding->ruleId, $findings));

        self::assertContains(CyclomaticComplexityRule::ID, $ruleIds);
        self::assertContains(CognitiveComplexityRule::ID, $ruleIds);
        self::assertContains(NestingDepthRule::ID, $ruleIds);

        $fingerprints = array_map(static fn ($finding): string => $finding->fingerprint(), $findings);

        self::assertCount(count($fingerprints), array_unique($fingerprints), 'Complexity fixture should not produce duplicate fingerprints.');
    }

    /**
     * Require the simple fixture to remain free of findings from registered complexity rules.
     *
     * @return void - Asserts the simple fixture has no complexity findings.
     */
    public function testSimpleFixtureProducesNoComplexityFindings(): void
    {
        $phpFileParser = new PhpFileParser();
        $unit          = $phpFileParser->parse(new SourceFile(
            __DIR__ . '/../../Fixtures/Complexity/simple.php',
            'tests/Fixtures/Complexity/simple.php',
        ));

        $registry = RuleRegistry::defaults();
        $config   = AnalysisConfig::fromRegistry($registry);
        $findings = $registry->analyse([$unit], new RuleContext(__DIR__ . '/../../..', $config));

        $complexityFindings = array_filter($findings, static fn ($finding) => str_starts_with($finding->ruleId, 'complexity.'));
        self::assertSame([], array_values($complexityFindings));
    }

    /**
     * A closure is as hard to follow in a call, a condition or a loop's list as when a variable holds it first.
     * The methods of an anonymous class are measured on their own, so the function around them stays flat.
     *
     * @return void - Asserts the same cognitive complexity and nesting depth for both spellings in every statement, and none for the class.
     */
    public function testClosuresMeasureTheSameWhereverTheyStand(): void
    {
        $closure    = 'function ($row) { foreach ($row as $cell) { if ($cell) { save($cell > 1 ? 1 : 0); } else { skip(); } } }';
        $statements = [
            'return %s;', 'if (%s) { }', 'if ($rows) { } elseif (%s) { }', 'switch (%s) { }',
            'for (; %s;) { }', 'foreach (%s as $row) { }', 'while (%s) { }', 'do { } while (%s);',
        ];
        $held   = array_map(fn (string $statement): array => $this->measure("\$run = {$closure}; " . sprintf($statement, 'array_map($run, $rows)')), $statements);
        $passed = array_map(fn (string $statement): array => $this->measure(sprintf($statement, "array_map({$closure}, \$rows)")), $statements);

        self::assertSame([10, 3], $held[0]);
        self::assertSame($held, $passed);
        self::assertSame([0, 0], $this->measure("return new class { public function run(\$rows) { return array_map({$closure}, \$rows); } };"));
    }

    /**
     * Measures one function body with both rules.
     *
     * @param string $body - PHP statements of the function.
     *
     * @return array{int, int} - Cognitive complexity and nesting depth.
     */
    private function measure(string $body): array
    {
        $tree     = (new ParserFactory())->createForNewestSupportedVersion()->parse("<?php function sample(\$rows) { {$body} }") ?? [];
        $function = (new NodeFinder())->findFirstInstanceOf($tree, Function_::class);
        self::assertInstanceOf(Function_::class, $function);

        return [CognitiveComplexityRule::computeCognitiveComplexity($function), NestingDepthRule::computeMaximumNestingDepth($function)];
    }

    /**
     * Verify config override changes complexity findings.
     *
     * @return void - Asserts tightened thresholds produce more complexity findings than the default configuration.
     */
    public function testConfigOverrideChangesComplexityFindings(): void
    {
        $phpFileParser = new PhpFileParser();
        $unit          = $phpFileParser->parse(new SourceFile(
            __DIR__ . '/../../Fixtures/Complexity/cyclomatic.php',
            'tests/Fixtures/Complexity/cyclomatic.php',
        ));

        $registry = RuleRegistry::defaults();

        $defaultConfig   = AnalysisConfig::fromRegistry($registry);
        $defaultFindings = array_filter(
            $registry->analyse([$unit], new RuleContext(__DIR__ . '/../../..', $defaultConfig)),
            static fn ($finding) => str_starts_with($finding->ruleId, 'complexity.'),
        );

        $tightConfig = AnalysisConfig::fromRegistry($registry)
            ->withRuleSettings(CyclomaticComplexityRule::ID, new RuleSettings(true, ['warning' => 1, 'error' => 5]))
            ->withRuleSettings(CognitiveComplexityRule::ID, new RuleSettings(true, ['warning' => 1, 'error' => 5]))
            ->withRuleSettings(NestingDepthRule::ID, new RuleSettings(true, ['warning' => 1, 'error' => 3]))
            ->withRuleSettings(HalsteadVolumeRule::ID, new RuleSettings(true, ['warning' => 10, 'error' => 50]))
            ->withRuleSettings(MaintainabilityIndexRule::ID, new RuleSettings(true, ['warning' => 90, 'error' => 70]));

        $tightFindings = array_filter(
            $registry->analyse([$unit], new RuleContext(__DIR__ . '/../../..', $tightConfig)),
            static fn ($finding) => str_starts_with($finding->ruleId, 'complexity.'),
        );

        self::assertGreaterThan(count($defaultFindings), count($tightFindings));
    }
}

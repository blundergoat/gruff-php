<?php

declare(strict_types=1);

namespace GruffPhp\Rules\TestQuality;

use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use GruffPhp\Rules\Shared\NodeIndex;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** Finds PHPUnit equality constraints constructed in a test and discarded without comparing a value. */
final readonly class DiscardedCheckRule implements RuleInterface
{
    /** Identifier for the opt-in discarded constraint rule. */
    public const ID = 'test-quality.discarded-check';

    /** @return RuleDefinition - Catalogue metadata for the supported PHPUnit constraint factories. */
    public function definition(): RuleDefinition
    {
        return new RuleDefinition(
            id: self::ID,
            name: 'Discarded PHPUnit constraint',
            pillar: Pillar::TestQuality,
            tier: RuleTier::V01,
            defaultSeverity: Severity::Warning,
            confidence: Confidence::Medium,
            isEnabledByDefault: false,
            description: 'Flags PHPUnit equalTo() and identicalTo() constraints that a test discards or uses as boolean operands.',
            falsePositiveShapes: [[
                'shape' => 'A custom test base supplies its own constraint and mock factory methods.',
                'mitigation' => 'Inspect the resolved method. An explicit call to assertThat() or with() consumes a real PHPUnit constraint.',
            ]],
        );
    }

    /**
     * @param AnalysisUnit $analysisUnit - Test file with parent-linked PHP syntax nodes.
     * @param RuleContext $ruleContext - Unused because this rule has no thresholds.
     * @return list<Finding> - One diagnostic per affected constraint line.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $findings = [];
        foreach (NodeIndex::nodesOf($analysisUnit, Stmt\ClassMethod::class) as $method) {
            $class = TestQualityNodeHelper::parentClass($method);
            if ($class === null || $class->extends === null || !$method->isPublic()
                || (!str_starts_with($method->name->toString(), 'test') && !TestQualityNodeHelper::isTestMethod($method))) {
                continue;
            }
            $direct = $this->resolvedClassName($class->extends) === 'phpunit\framework\testcase';
            $calls = NodeIndex::descendantsOfAny($method, [Expr\MethodCall::class, Expr\StaticCall::class]);
            if (!$direct && !(TestQualityNodeHelper::extendsTestCase($class) && $this->usesMockFactory($calls, $method))) {
                continue;
            }
            $reported = [];
            foreach ($calls as $call) {
                $name = TestQualityNodeHelper::callName($call);
                if (!in_array($name, ['equalto', 'identicalto'], true)
                    || !$this->isTestReceiver($call, $class, $name, $direct) || !$this->isDiscarded($call)
                    || !$this->belongsToMethod($call, $method)) {
                    continue;
                }
                $line = $call->getStartLine();
                if (isset($reported[$line])) {
                    continue;
                }
                $reported[$line] = true;
                $findings[] = new Finding(
                    ruleId: self::ID,
                    message: 'This test constructs a PHPUnit constraint and discards it without comparing an actual value.',
                    filePath: $analysisUnit->file->displayPath,
                    line: $line,
                    severity: Severity::Warning,
                    pillar: Pillar::TestQuality,
                    tier: RuleTier::V01,
                    confidence: Confidence::Medium,
                    symbol: ($class->name?->toString() ?? 'anonymous') . '::' . $method->name->toString() . '()',
                    remediation: 'Pass the constraint to assertThat() or with(), or assert the actual callback arguments directly.',
                );
            }
        }
        return $findings;
    }

    /**
     * @param Node\Name $name - Class reference resolved by the file parser.
     * @return string - Lowercase qualified class name, or an empty string when unresolved.
     */
    private function resolvedClassName(Node\Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');
        return $resolved instanceof Node\Name ? strtolower($resolved->toString()) : '';
    }

    /**
     * @param list<Expr\MethodCall|Expr\StaticCall> $calls - Calls in a candidate custom test case.
     * @param Stmt\ClassMethod $method - Method whose mock setup corroborates the inherited factory.
     * @return bool - Whether the test uses an instance PHPUnit mock factory.
     */
    private function usesMockFactory(array $calls, Stmt\ClassMethod $method): bool
    {
        foreach ($calls as $call) {
            if ($call instanceof Expr\MethodCall && $call->var instanceof Expr\Variable && $call->var->name === 'this'
                && !$call->isFirstClassCallable() && in_array(TestQualityNodeHelper::callName($call), ['createmock', 'getmockbuilder'], true)
                && $this->belongsToMethod($call, $method)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param Expr $call - Candidate factory invocation.
     * @param Stmt\Class_ $class - Test class that may declare an unrelated helper.
     * @param string $name - Candidate method name.
     * @param bool $direct - Whether parent resolves to the PHPUnit TestCase itself.
     * @return bool - Whether the invocation uses the test instance or its static PHPUnit methods.
     */
    private function isTestReceiver(Expr $call, Stmt\Class_ $class, string $name, bool $direct): bool
    {
        if ($call instanceof Expr\MethodCall && !$call->isFirstClassCallable()) {
            return $call->var instanceof Expr\Variable && $call->var->name === 'this' && $class->getMethod($name) === null;
        }
        if (!$call instanceof Expr\StaticCall || $call->isFirstClassCallable() || !$call->class instanceof Node\Name) {
            return false;
        }
        return match (strtolower($call->class->toString())) {
            'self', 'static' => $class->getMethod($name) === null,
            'parent' => $direct,
            default => in_array($this->resolvedClassName($call->class), ['phpunit\framework\assert', 'phpunit\framework\testcase'], true),
        };
    }

    /**
     * @param Node $node - Expression producing the constraint.
     * @return bool - Whether the constraint or enclosing match result is discarded or converted to a boolean.
     */
    private function isDiscarded(Node $node): bool
    {
        $parent = $node->getAttribute('parent');
        if ($parent instanceof Stmt\Expression) {
            return true;
        }
        if ($parent instanceof Expr\BinaryOp\BooleanAnd || $parent instanceof Expr\BinaryOp\BooleanOr
            || $parent instanceof Expr\BinaryOp\LogicalAnd || $parent instanceof Expr\BinaryOp\LogicalOr) {
            return true;
        }
        if ($parent instanceof Node\MatchArm && $parent->body === $node) {
            $match = $parent->getAttribute('parent');
            return $match instanceof Expr\Match_ && $this->isDiscarded($match);
        }
        return false;
    }

    /**
     * @param Node $node - Factory call, possibly in a mock callback.
     * @param Node $method - Collected PHPUnit method owning the test.
     * @return bool - Whether the call belongs to this method without crossing into a nested class.
     */
    private function belongsToMethod(Node $node, Node $method): bool
    {
        for ($parent = $node->getAttribute('parent'); $parent instanceof Node; $parent = $parent->getAttribute('parent')) {
            if ($parent instanceof Stmt\ClassMethod || $parent instanceof Stmt\ClassLike || $parent instanceof Stmt\Function_) {
                return $parent === $method;
            }
        }
        return false;
    }
}

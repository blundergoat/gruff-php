<?php

declare(strict_types=1);

namespace GruffPhp\Rules\TestQuality;

use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use GruffPhp\Rules\Security\SecurityNodeHelper;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;

/**
 * Flags reflection that reads or writes state, invokes members, opens members with setAccessible(true), or bypasses constructors in tests.
 * Tracks local reflection receivers and selected closure binding calls without resolving member visibility.
 * Emits at most one warning per test scope, at high confidence.
 */
final readonly class PrivateReflectionRule implements RuleInterface
{
    /**
     * Stable identifier for the private reflection rule.
     */
    public const ID = 'test-quality.private-reflection';

    /** @var array<string, list<string>> - Operations that can reach implementation details through each reflector. */
    private const ACCESS_METHODS = [
        'reflectionclass'         => ['getconstant', 'getconstants', 'getstaticproperties', 'getstaticpropertyvalue', 'setstaticpropertyvalue', 'getdefaultproperties', 'newinstancewithoutconstructor'],
        'reflectionmethod'        => ['invoke', 'invokeargs', 'getclosure'],
        'reflectionproperty'      => ['getvalue', 'setvalue', 'getrawvalue', 'setrawvalue', 'setrawvaluewithoutlazyinitialization'],
    ];

    /**
     * Describes the private-reflection rule for the registry and reports.
     *
     * @return RuleDefinition - Rule metadata and defaults.
     */
    public function definition(): RuleDefinition
    {

        return new RuleDefinition(
            id:              self::ID,
            name:            'Private member reflection',
            pillar:          Pillar::TestQuality,
            tier:            RuleTier::V01,
            defaultSeverity: Severity::Warning,
            confidence:      Confidence::High,
        );
    }

    /**
     * Reports test scopes containing a recognized reflection or binding pattern.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit to inspect.
     * @param RuleContext  $ruleContext - Unused; the rule interface requires it, and this rule reads no options or project root.
     *
     * @return list<Finding> - At most one finding per matching test scope; empty when no scope matches.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $nodeFinder = new NodeFinder();
        $findings   = [];


        foreach (TestQualityNodeHelper::testScopes($analysisUnit) as $scope) {
            $reflectionNode = $this->firstPrivateAccess($nodeFinder, $scope);

            if (!$reflectionNode instanceof Node) {
                continue;
            }

            $findings[] = new Finding(
                ruleId:      self::ID,
                message:     sprintf('%s uses reflection to reach implementation details.', $scope->symbol),
                filePath:    $analysisUnit->file->displayPath,
                line:        $reflectionNode->getStartLine(),
                severity:    Severity::Warning,
                pillar:      Pillar::TestQuality,
                tier:        RuleTier::V01,
                confidence:  Confidence::High,
                symbol:      $scope->symbol,
                remediation: 'Test behavior through public contracts instead of private members.',
            );
        }

        return $findings;
    }

    /**
     * Walks one test in evaluation order and returns the first reflection call that reaches implementation details.
     * Tracks which locals hold reflectors, so an access through an assigned variable is recognised.
     *
     * @param NodeFinder $finder - Traverses the test statements.
     * @param TestQualityScope $scope - Test whose reflection receivers are tracked.
     * @return Node|null - First matching call; null when the test only queries metadata or uses no reflection, so it gets no finding.
     */
    private function firstPrivateAccess(NodeFinder $finder, TestQualityScope $scope): ?Node
    {
        $nodes = $finder->find($scope->statements, static fn(Node $node): bool => $node instanceof Expr\Assign
            || $node instanceof Expr\MethodCall
            || $node instanceof Expr\StaticCall);
        // Right-hand side calls run before assigning their result, including when the target is the receiver.
        usort($nodes, static fn(Node $left, Node $right): int => [$left->getEndFilePos(), -$left->getStartFilePos()]
            <=> [$right->getEndFilePos(), -$right->getStartFilePos()]);
        $locals = [];
        foreach ($nodes as $node) {
            // Assigning a non-reflector to a local clears its type, so later invoke() or getValue() calls on it are not flagged.
            if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $locals[$node->var->name] = $this->reflectionType($node->expr, $locals);
            } elseif ($this->isPrivateReflectionNode($node, $locals)) {
                return $node;
            }
        }

        return null;
    }

    /**
     * Tests whether a call reaches state or invokes code through reflection, calls setAccessible(true), or binds a closure.
     *
     * @param Node $node - Candidate call to classify.
     * @param array<string, string|null> $locals - Types of local variables as last assigned.
     * @return bool - True for a recognized access or binding.
     */
    private function isPrivateReflectionNode(Node $node, array $locals): bool
    {
        if ($node instanceof Expr\StaticCall && $node->class instanceof Name) {
            return !$node->isFirstClassCallable()
                && SecurityNodeHelper::className($node->class) === 'closure'
                && TestQualityNodeHelper::callName($node) === 'bind';
        }

        // A first-class callable such as $method->invoke(...) only creates a closure, so nothing is accessed yet.
        if (!$node instanceof Expr\MethodCall || $node->isFirstClassCallable()) {
            return false;
        }

        $name = TestQualityNodeHelper::callName($node);
        $type = $this->reflectionType($node->var, $locals);

        // setAccessible(true) only serves to reach a private member, so it counts on any receiver, such as a property from a loop.
        return $name === 'bindto'
            || ($name === 'setaccessible' && TestQualityNodeHelper::literalValue(TestQualityNodeHelper::firstArgValue($node)) === true)
            || ($type !== null && in_array($name, self::ACCESS_METHODS[$type], true));
    }

    /**
     * Resolves reflection objects, local aliases, and members returned by a class reflector.
     *
     * @param Expr $expr - Local, construction or call whose reflection type is sought.
     * @param array<string, string|null> $locals - Types of known locals.
     * @return string|null - Lowercase reflector class name keyed in ACCESS_METHODS, or null for an unrecognised receiver.
     */
    private function reflectionType(Expr $expr, array $locals): ?string
    {
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $locals[$expr->name] ?? null;
        }
        if ($expr instanceof Expr\New_) {
            $class = SecurityNodeHelper::className($expr->class);
            return $class !== null && isset(self::ACCESS_METHODS[$class]) ? $class : null;
        }
        // Members fetched from a class reflector are tracked, so a chained getMethod('x')->invoke() is flagged.
        if ($expr instanceof Expr\MethodCall && !$expr->isFirstClassCallable()
            && $this->reflectionType($expr->var, $locals) === 'reflectionclass'
        ) {
            return match (TestQualityNodeHelper::callName($expr)) {
                'getmethod', 'getconstructor' => 'reflectionmethod',
                'getproperty'                 => 'reflectionproperty',
                default                       => null,
            };
        }

        return null;
    }
}

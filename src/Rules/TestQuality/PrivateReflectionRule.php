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
use PhpParser\Node\Stmt;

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
        $findings   = [];


        foreach (TestQualityNodeHelper::testScopes($analysisUnit) as $scope) {
            $locals = [];
            $reflectionNode = $this->firstPrivateAccess($scope->statements, $locals);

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
     * @param array<mixed> $nodes - Sibling statements or expression children to inspect.
     * @param array<string, array<string, true>> $locals - Possible reflector types by local variable.
     * @return Node|null - The earliest access found in these children.
     */
    private function firstPrivateAccess(array $nodes, array &$locals): ?Node
    {
        foreach ($nodes as $node) {
            // A nested class owns its own test code and its own variables.
            if (!$node instanceof Node || $node instanceof Stmt\ClassLike) {
                continue;
            }
            $scope = $node instanceof Node\FunctionLike ? $this->capturedLocals($node, $locals) : $locals;
            $access = $this->scanChildren($node, $scope);
            // Place the finding on the first private access inside the expression being evaluated.
            if ($access !== null) {
                return $access;
            }
            if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $scope[$node->var->name] = $this->reflectionTypes($node->expr, $scope);
            } elseif ($this->isPrivateReflectionNode($node, $scope)) {
                return $node;
            }
            // A nested callable keeps its assignments private to that scope.
            if (!$node instanceof Node\FunctionLike) {
                $locals = $scope;
            }
        }
        return null;
    }

    /**
     * Keep nested callable variables separate and import only their explicit or implicit captures.
     * @param Node\FunctionLike $callable - Callable whose local scope is beginning.
     * @param array<string, array<string, true>> $outer - Variables visible at the declaration.
     * @return array<string, array<string, true>> - Captured variables after parameter shadowing.
     */
    private function capturedLocals(Node\FunctionLike $callable, array $outer): array
    {
        $scope = $callable instanceof Expr\ArrowFunction ? $outer : [];
        // A conventional closure sees only the variables it explicitly captures from the outer test.
        foreach ($callable instanceof Expr\Closure ? $callable->uses : [] as $use) {
            // A named capture can retain a known reflector type from the surrounding scope.
            if (is_string($use->var->name)) {
                $scope[$use->var->name] = $outer[$use->var->name] ?? [];
            }
        }
        // Parameters can shadow an outer variable, even when the parameter uses the same name.
        foreach ($callable->getParams() as $param) {
            // Forget an inherited reflector binding when this callable declares a parameter with that name.
            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                unset($scope[$param->var->name]);
            }
        }
        return $scope;
    }

    /**
     * Apply child effects in order and merge the possible types at conditional and loop exits.
     * @param Node $node - Parent whose expressions and statement lists are traversed.
     * @param array<string, array<string, true>> $locals - Receiver types before and after the parent.
     * @return Node|null - First private access to report, or null when these child expressions show none.
     */
    private function scanChildren(Node $node, array &$locals): ?Node
    {
        $exits = [];
        // Follow execution order so a variable’s type reflects the assignments the test has already made.
        foreach ($this->childGroups($node) as $field => $children) {
            $branch = $locals;
            // Inside a foreach body, the loop variable may hold a reflected property or method from the collection.
            if ($node instanceof Stmt\Foreach_ && $field === 'stmts' && $node->valueVar instanceof Expr\Variable && is_string($node->valueVar->name)) {
                $branch[$node->valueVar->name] = $this->elementTypes($this->reflectionTypes($node->expr, $locals));
            }
            $access = $this->firstPrivateAccess($children, $branch);
            // Point the finding at the first access that uses reflection to reach private code.
            if ($access !== null) {
                return $access;
            }
            // Keep each possible branch separate until the scan reaches the code after it.
            if ($this->isConditionalField($node, $field)) {
                $exits[] = $branch;
            } else {
                $locals = $branch;
            }
        }
        // After a conditional, a variable may hold a reflector from any branch that could have run.
        if ($exits !== []) {
            // A loop may never run and an if without an else may skip its body. Keep the incoming types for that path.
            if (!($node instanceof Stmt\If_ && $node->else !== null) && !$node instanceof Expr\Ternary) {
                $exits[] = $locals;
            }
            $locals = [];
            // An assignment in one alternative cannot erase a possible reflector from another.
            foreach ($exits as $exit) {
                // Keep the possible reflector types for each local variable used later in the test.
                foreach ($exit as $name => $types) {
                    $locals[$name] = ($locals[$name] ?? []) + $types;
                }
            }
        }
        return null;
    }

    /**
     * Yield direct fields while keeping each elseif arm independent of its siblings.
     * @param Node $node - Parent whose children are examined in evaluation order.
     * @return \Generator<string, array<mixed>> - Child nodes grouped by the field they occupy.
     */
    private function childGroups(Node $node): \Generator
    {
        // Read the test’s expressions in order so later private access sees the appropriate receiver.
        foreach ($node->getSubNodeNames() as $field) {
            $child = $node->{$field};
            // Each elseif begins a separate alternative from the same incoming bindings.
            if ($node instanceof Stmt\If_ && $field === 'elseifs') {
                // An assignment in one elseif must not change how a sibling elseif is analysed.
                foreach ($node->elseifs as $alternative) {
                    // A failed condition still updates the locals seen by the next alternative.
                    yield 'cond' => [$alternative->cond];
                    yield 'stmts' => $alternative->stmts;
                }
            } elseif ($child instanceof Node) {
                yield $field => [$child];
            } elseif (is_array($child) && ($child !== [] || ($node instanceof Stmt\If_ && $field === 'stmts'))) {
                // Even an empty first arm skips assignments in every later elseif condition.
                yield $field => $child;
            }
        }
    }

    /**
     * Identify statement and expression arms that can be skipped on another path.
     * @param Node $node - Parent of the candidate arm.
     * @param string $field - AST field containing the child.
     * @return bool - True for an optional loop body or a conditional arm.
     */
    private function isConditionalField(Node $node, string $field): bool
    {
        return (($node instanceof Stmt\If_ || $node instanceof Expr\Ternary) && $field !== 'cond')
            || ($field === 'stmts' && ($node instanceof Stmt\Foreach_ || $node instanceof Stmt\For_ || $node instanceof Stmt\While_));
    }

    /**
     * Tests whether a call reaches state or invokes code through reflection, calls setAccessible(true), or binds a closure.
     *
     * @param Node $node - Candidate call to classify.
     * @param array<string, array<string, true>> $locals - Types of local variables as last assigned.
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
        // For this rule, setAccessible(true) only serves as a signal of private access. Both it and bindTo match even when the receiver type is unknown.
        if ($name === 'bindto' || ($name === 'setaccessible' && TestQualityNodeHelper::literalValue(TestQualityNodeHelper::firstArgValue($node)) === true)) {
            return true;
        }
        // A receiver can have several possible reflector types after a conditional.
        foreach ($this->reflectionTypes($node->var, $locals) as $type => $_) {
            // Report an access method only if at least one possible reflector type supports it.
            if (in_array($name, self::ACCESS_METHODS[$type] ?? [], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Resolves reflection objects, local aliases, and members returned by a class reflector.
     *
     * @param Expr $expr - Local, construction or call whose reflection type is sought.
     * @param array<string, array<string, true>> $locals - Types of known locals.
     * @return array<string, true> Possible reflector or collection types. Empty when the receiver supplies no evidence of private access.
     */
    private function reflectionTypes(Expr $expr, array $locals): array
    {
        if ($expr instanceof Expr\Assign) {
            return $this->reflectionTypes($expr->expr, $locals);
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $locals[$expr->name] ?? [];
        }
        if ($expr instanceof Expr\New_) {
            $class = SecurityNodeHelper::className($expr->class);
            return $class !== null && isset(self::ACCESS_METHODS[$class]) ? [$class => true] : [];
        }
        // Indexing a collection of reflected methods or properties can produce an individual reflector.
        if ($expr instanceof Expr\ArrayDimFetch) {
            return $this->elementTypes($this->reflectionTypes($expr->var, $locals));
        }
        if ($expr instanceof Expr\MethodCall && !$expr->isFirstClassCallable()
            && isset($this->reflectionTypes($expr->var, $locals)['reflectionclass'])
        ) {
            return match (TestQualityNodeHelper::callName($expr)) {
                'getmethod', 'getconstructor' => ['reflectionmethod' => true],
                'getproperty'                 => ['reflectionproperty' => true],
                'getmethods'                  => ['reflectionmethod[]' => true],
                'getproperties'               => ['reflectionproperty[]' => true],
                default                       => [],
            };
        }
        return [];
    }

    /**
     * Extract the member type from each possible reflection collection.
     * @param array<string, true> $collections - Types inferred for the indexed or iterated value.
     * @return array<string, true> - Possible reflector types for a collection entry. An empty set supplies no evidence of private access.
     */
    private function elementTypes(array $collections): array
    {
        $types = [];
        // A collection may contain several possible reflector types after a conditional.
        foreach ($collections as $type => $_) {
            // Only a collection type supplies a reflector for the indexed element or loop variable.
            if (str_ends_with($type, '[]')) {
                $types[substr($type, 0, -2)] = true;
            }
        }
        return $types;
    }
}

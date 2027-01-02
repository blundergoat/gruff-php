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
use GruffPhp\Rules\Shared\NodeIndex;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * Flags reflection that reads or writes state, invokes members or opens members with setAccessible(true) in tests.
 * Creating an object without its constructor reaches no hidden detail, so `newInstanceWithoutConstructor()` alone is not reported.
 * A literal property read is safe when the test file declares the property public on the known target class.
 * Writes, unknown targets and possible reads of non-public members still trigger a warning.
 *
 * Reports the first such access per test scope with high confidence.
 */
final readonly class PrivateReflectionRule implements RuleInterface
{
    /**
     * Stable identifier for the private reflection rule.
     */
    public const ID = 'test-quality.private-reflection';

    /** @var array<string, list<string>> - Operations that can reach implementation details through each reflector. */
    private const ACCESS_METHODS = [
        'reflectionclass' => ['getconstant', 'getconstants', 'getstaticproperties', 'getstaticpropertyvalue', 'setstaticpropertyvalue', 'getdefaultproperties'],
        'reflectionmethod' => ['invoke', 'invokeargs', 'getclosure'],
        'reflectionproperty' => ['getvalue', 'setvalue', 'getrawvalue', 'setrawvalue', 'setrawvaluewithoutlazyinitialization'],
        'publicproperty' => ['setvalue', 'setrawvalue', 'setrawvaluewithoutlazyinitialization'],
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
     * @param RuleContext  $ruleContext  - Unused; the rule interface requires it, and this rule reads no options or project root.
     *
     * @return list<Finding> - At most one finding per matching test scope; empty when no scope matches.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $scopes = TestQualityNodeHelper::testScopes($analysisUnit);
        // Every access this rule reports needs one of these names in the source. Without them, skip the walk that tracks each variable.
        if ($scopes === [] || preg_match('/reflection|setaccessible|bind/i', $analysisUnit->source) !== 1) {
            return [];
        }
        $findings = [];
        $classes  = [];
        // An unresolved or duplicate declaration cannot prove that a property is public.
        foreach (NodeIndex::nodesOf($analysisUnit, Stmt\Class_::class) as $class) {
            if (isset($class->namespacedName)) {
                $name           = $class->namespacedName->toLowerString();
                $classes[$name] = array_key_exists($name, $classes) ? null : $class;
            }
        }

        foreach ($scopes as $scope) {
            $locals         = [];
            $reflectionNode = $this->firstPrivateAccess($scope->statements, $locals, $classes);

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
     * @param array<mixed>                       $nodes   - Sibling statements or expression children to inspect.
     * @param array<string, array<string, true>> $locals  - Possible target and reflector types by local variable.
     * @param array<string, Stmt\Class_|null>    $classes - File declarations, with ambiguous names mapped to null.
     * @return Node|null - The earliest access found in these children.
     */
    private function firstPrivateAccess(array $nodes, array &$locals, array $classes): ?Node
    {
        foreach ($nodes as $node) {
            // A nested class owns its own test code and its own variables.
            if (!$node instanceof Node || $node instanceof Stmt\ClassLike) {
                continue;
            }
            $scope  = $node instanceof Node\FunctionLike ? $this->capturedLocals($node, $locals) : $locals;
            $access = $this->scanChildren($node, $scope, $classes);
            // Place the finding on the first private access inside the expression being evaluated.
            if ($access !== null) {
                return $access;
            }
            if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $scope[$node->var->name] = $this->reflectionTypes($node->expr, $scope, $classes);
            } elseif ($this->isPrivateReflectionNode($node, $scope, $classes)) {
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
     * Carries outer variables into arrow functions and explicit captures into closures.
     *
     * @param Node\FunctionLike                  $callable - Callable whose local scope is beginning.
     * @param array<string, array<string, true>> $outer    - Variables visible at the declaration.
     * @return array<string, array<string, true>> - Captured variables after parameter shadowing.
     */
    private function capturedLocals(Node\FunctionLike $callable, array $outer): array
    {
        $scope = $callable instanceof Expr\ArrowFunction ? $outer : [];
        // A conventional closure sees only the variables it explicitly captures from the outer test.
        foreach ($callable instanceof Expr\Closure ? $callable->uses : [] as $use) {
            if (is_string($use->var->name)) {
                $scope[$use->var->name] = $outer[$use->var->name] ?? [];
            }
        }
        // A parameter shadows any captured reflector with the same name.
        foreach ($callable->getParams() as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                unset($scope[$param->var->name]);
            }
        }
        return $scope;
    }

    /**
     * Tracks assignments as the test runs and combines possible reflector types where branches rejoin.
     *
     * @param Node                               $node    - Parent whose expressions and statement lists are traversed.
     * @param array<string, array<string, true>> $locals  - Receiver types before and after the parent.
     * @param array<string, Stmt\Class_|null>    $classes - File declarations used to check member visibility.
     * @return Node|null - First private access to report, or null when these child expressions show none.
     */
    private function scanChildren(Node $node, array &$locals, array $classes): ?Node
    {
        if ($node instanceof Stmt\TryCatch) {
            return $this->scanTryCatch($node, $locals, $classes);
        }

        if ($node instanceof Stmt\Switch_) {
            return $this->scanSwitch($node, $locals, $classes);
        }

        $exits = [];
        $exhaustive = ($node instanceof Stmt\If_ && $node->else !== null) || ($node instanceof Expr\Ternary && $node->if !== null);
        foreach ($this->childGroups($node) as $field => $children) {
            $branch = $locals;
            // Inside a foreach body, the loop variable may hold a reflected property or method from the collection.
            if ($node instanceof Stmt\Foreach_ && $field === 'stmts' && $node->valueVar instanceof Expr\Variable && is_string($node->valueVar->name)) {
                $branch[$node->valueVar->name] = $this->elementTypes($this->reflectionTypes($node->expr, $locals, $classes));
            }
            $access = $this->firstPrivateAccess($children, $branch, $classes);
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
        if ($exits !== []) {
            // In `$ok ?: ($r = null)`, a truthy `$ok` leaves the original reflector in scope. Keep that path too.
            if (!$exhaustive) {
                $exits[] = $locals;
            }
            $locals = $this->mergeBindings($exits);
        }
        return null;
    }

    /**
     * A switch can skip every case unless it has a default. Each case can also be entered directly.
     *
     * @param Stmt\Switch_ $node - Subject and alternative case bodies.
     * @param array<string, array<string, true>> $locals - Receiver types before and after the switch.
     * @param array<string, Stmt\Class_|null> $classes - Declarations used to resolve property visibility.
     *
     * @return Node|null - First private access in the subject or a case.
     */
    private function scanSwitch(Stmt\Switch_ $node, array &$locals, array $classes): ?Node
    {
        $access = $this->firstPrivateAccess([$node->cond], $locals, $classes);
        if ($access !== null) {
            return $access;
        }

        $exits = [];
        $hasDefault = false;
        $fallthrough = null;
        foreach ($node->cases as $case) {
            $hasDefault = $hasDefault || $case->cond === null;
            // A case can match directly or inherit a reflector assigned by the previous case.
            $branch = $fallthrough === null ? $locals : $this->mergeBindings([$locals, $fallthrough]);
            $access = $this->firstPrivateAccess([$case], $branch, $classes);
            if ($access !== null) {
                return $access;
            }
            // Grouped case labels share the following body. A break sends the current bindings directly past the switch.
            if (end($case->stmts) instanceof Stmt\Break_) {
                $exits[] = $branch;
                $fallthrough = null;
            } else {
                $fallthrough = $branch;
            }
        }
        if ($fallthrough !== null) {
            $exits[] = $fallthrough;
        }
        // Without a default, every case can miss and leave the original bindings intact.
        if (!$hasDefault || $exits === []) {
            $exits[] = $locals;
        }
        $locals = $this->mergeBindings($exits);

        return null;
    }

    /**
     * A catch may see the original reflector or the one assigned in the try block, depending on when the exception occurs.
     *
     * @param Stmt\TryCatch $node - Alternatives whose normal exits all run the same finally block.
     * @param array<string, array<string, true>> $locals - Possible receiver types before and after the statement.
     * @param array<string, Stmt\Class_|null> $classes - Local declarations used to check member visibility.
     *
     * @return Node|null - First private access across the alternatives or the shared cleanup.
     */
    private function scanTryCatch(Stmt\TryCatch $node, array &$locals, array $classes): ?Node
    {
        $tryExit = $locals;
        $access  = $this->firstPrivateAccess($node->stmts, $tryExit, $classes);
        if ($access !== null) {
            return $access;
        }

        $exits = [$tryExit];
        foreach ($node->catches as $catch) {
            $branch = $this->mergeBindings([$locals, $tryExit]);
            $access = $this->firstPrivateAccess($catch->stmts, $branch, $classes);
            if ($access !== null) {
                return $access;
            }
            $exits[] = $branch;
        }
        $locals = $this->mergeBindings($exits);

        // An unconditional assignment in finally replaces the receiver on every path that continues past the statement.
        return $this->firstPrivateAccess($node->finally->stmts ?? [], $locals, $classes);
    }

    /**
     * Preserve an unknown target even if another branch assigns a known class.
     * Otherwise a conditional assignment could make a later property read look public on every path.
     *
     * @param non-empty-list<array<string, array<string, true>>> $exits - Bindings at the end of each alternative.
     * @return array<string, array<string, true>> - Every possible type, including paths where the target is unknown.
     */
    private function mergeBindings(array $exits): array
    {
        $locals = [];
        foreach (array_keys(array_replace(...$exits)) as $name) {
            $locals[$name] = [];
            foreach ($exits as $exit) {
                $locals[$name] += ($exit[$name] ?? []) ?: ['unknown' => true];
            }
        }
        return $locals;
    }

    /**
     * Assignments in a failed elseif condition carry over to the next branch. Assignments in its body stay on that branch.
     *
     * @param Node $node - Parent whose children are examined in evaluation order.
     * @return \Generator<string, array<mixed>> - Child nodes grouped by the field they occupy.
     */
    private function childGroups(Node $node): \Generator
    {
        foreach ($node->getSubNodeNames() as $field) {
            $child = $node->{$field};
            if ($node instanceof Stmt\If_ && $field === 'elseifs') {
                foreach ($node->elseifs as $alternative) {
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
     * @param Node   $node  - Parent of the candidate arm.
     * @param string $field - AST field containing the child.
     * @return bool - True for an optional loop body, conditional arm or short-circuited operand.
     */
    private function isConditionalField(Node $node, string $field): bool
    {
        // The left operand always runs. The right operand can leave a previous reflector or target in place.
        if ($field === 'right') {
            return $node instanceof Expr\BinaryOp\BooleanAnd || $node instanceof Expr\BinaryOp\BooleanOr
                || $node instanceof Expr\BinaryOp\LogicalAnd || $node instanceof Expr\BinaryOp\LogicalOr || $node instanceof Expr\BinaryOp\Coalesce;
        }

        return ($node instanceof Expr\AssignOp\Coalesce && $field === 'expr')
            || (($node instanceof Stmt\If_ || $node instanceof Expr\Ternary) && $field !== 'cond')
            || ($field === 'stmts' && ($node instanceof Stmt\Foreach_ || $node instanceof Stmt\For_ || $node instanceof Stmt\While_));
    }

    /**
     * Tests whether a call reaches state or invokes code through reflection, calls setAccessible(true), or binds a closure.
     *
     * @param Node                               $node    - Candidate call to classify.
     * @param array<string, array<string, true>> $locals  - Types of local variables as last assigned.
     * @param array<string, Stmt\Class_|null>    $classes - File declarations used to check member visibility.
     * @return bool - True for a recognized access or binding.
     */
    private function isPrivateReflectionNode(Node $node, array $locals, array $classes): bool
    {
        if ($node instanceof Expr\StaticCall && $node->class instanceof Name) {
            return SecurityNodeHelper::className($node->class) === 'closure'
                && TestQualityNodeHelper::callName($node) === 'bind'
                && $this->entersAnotherClass($node, 2);
        }

        // A first-class callable such as $method->invoke(...) only creates a closure, so nothing is accessed yet.
        if (!$node instanceof Expr\MethodCall || $node->isFirstClassCallable()) {
            return false;
        }

        $name = TestQualityNodeHelper::callName($node);
        if ($name === 'bindto') {
            return $this->entersAnotherClass($node, 1);
        }
        // The rule treats setAccessible(true) as a sign of private access even when it cannot identify the receiver.
        if ($name === 'setaccessible' && TestQualityNodeHelper::literalValue(TestQualityNodeHelper::firstArgValue($node)) === true) {
            return true;
        }
        // A receiver can have several possible reflector types after a conditional.
        foreach ($this->reflectionTypes($node->var, $locals, $classes) as $type => $_) {
            // Report an access method only if at least one possible reflector type supports it.
            if (in_array($name, self::ACCESS_METHODS[$type] ?? [], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Tells whether a closure is bound to the scope of a class other than the test's own.
     * Only the scope argument opens private members. `$handler->bindTo($this)` changes `$this` and nothing else.
     *
     * @param Expr\MethodCall|Expr\StaticCall $call       - Call to `bindTo()` or `Closure::bind()`.
     * @param int                             $scopeIndex - Position of the scope argument in that call.
     * @return bool - False when the closure keeps its scope, loses it, or gets the test's own class.
     */
    private function entersAnotherClass(Expr\MethodCall|Expr\StaticCall $call, int $scopeIndex): bool
    {
        $scope = SecurityNodeHelper::argumentValue($call->args, $scopeIndex, ['newScope']);

        return match (true) {
            $scope === null, $scope instanceof Node\Scalar\MagicConst\Class_ => false,
            $scope instanceof Expr\Variable => $scope->name !== 'this',
            $scope instanceof Expr\ConstFetch => $scope->name->toLowerString() !== 'null',
            $scope instanceof Node\Scalar\String_ => $scope->value !== 'static',
            $scope instanceof Expr\ClassConstFetch => !$scope->class instanceof Name || !$scope->class->isSpecialClassName(),
            default => true,
        };
    }

    /**
     * Resolves reflection objects, local aliases, and members returned by a class reflector.
     *
     * @param Expr                               $expr    - Local, construction or call whose reflection type is sought.
     * @param array<string, array<string, true>> $locals  - Types of known locals.
     * @param array<string, Stmt\Class_|null>    $classes - File declarations used to check member visibility.
     * @return array<string, true> - Possible targets, reflectors or collections. Empty when the receiver is unknown.
     */
    private function reflectionTypes(Expr $expr, array $locals, array $classes): array
    {
        if ($expr instanceof Expr\Assign) {
            return $this->reflectionTypes($expr->expr, $locals, $classes);
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $locals[$expr->name] ?? [];
        }
        if ($expr instanceof Expr\ClassConstFetch && $expr->name instanceof Node\Identifier && $expr->name->toLowerString() === 'class') {
            return ['target:' . SecurityNodeHelper::className($expr->class) => true];
        }
        if ($expr instanceof Expr\New_) {
            return $this->constructedTypes($expr, $locals, $classes);
        }
        // Indexing a collection of reflected methods or properties can produce an individual reflector.
        if ($expr instanceof Expr\ArrayDimFetch) {
            return $this->elementTypes($this->reflectionTypes($expr->var, $locals, $classes));
        }
        if ($expr instanceof Expr\MethodCall && !$expr->isFirstClassCallable()) {
            $receivers = $this->reflectionTypes($expr->var, $locals, $classes);
            if (!isset($receivers['reflectionclass'])) {
                return [];
            }
            // A class reflector carries its target alongside its type. Only a single known target can establish public visibility.
            unset($receivers['reflectionclass']);
            $owner = count($receivers) === 1 ? array_key_first($receivers) : 'unknown';
            return match (TestQualityNodeHelper::callName($expr)) {
                'getmethod', 'getconstructor' => ['reflectionmethod' => true],
                'getproperty' => $this->propertyType($owner, TestQualityNodeHelper::firstArgValue($expr), $classes),
                'getmethods' => ['reflectionmethod[]' => true],
                'getproperties' => ['reflectionproperty[]' => true],
                default => [],
            };
        }
        return [];
    }

    /**
     * Carry the target class through local aliases and calls to ReflectionClass::getProperty().
     *
     * @param Expr\New_                          $expr    - Object or reflector construction in the test.
     * @param array<string, array<string, true>> $locals  - Bindings available at construction.
     * @param array<string, Stmt\Class_|null>    $classes - Same-file declarations by qualified name.
     * @return array<string, true> - Reflector kind or target class for a later reflection call.
     */
    private function constructedTypes(Expr\New_ $expr, array $locals, array $classes): array
    {
        $class = SecurityNodeHelper::className($expr->class);
        if ($class !== 'reflectionproperty' && $class !== 'reflectionclass') {
            return $class === 'reflectionmethod' ? [$class => true] : ['target:' . $class => true];
        }
        $target  = SecurityNodeHelper::argumentValue($expr->args, 0, ['objectOrClass']);
        $types   = $target === null ? [] : $this->reflectionTypes($target, $locals, $classes);
        $binding = count($types) === 1 ? array_key_first($types) : 'unknown';
        $owner   = str_starts_with($binding, 'target:') ? $binding : 'unknown';
        if ($class === 'reflectionclass') {
            return ['reflectionclass' => true, $owner => true];
        }
        $property = SecurityNodeHelper::argumentValue($expr->args, 1, ['property']);
        return $this->propertyType($owner, $property, $classes);
    }

    /**
     * Distinguishes public properties so reading one is allowed while writing it still counts as reflective access.
     *
     * @param string                          $owner    - Single known target binding, or unknown when alternatives disagree.
     * @param Expr|null                       $property - Property name argument, if supplied.
     * @param array<string, Stmt\Class_|null> $classes  - Same-file class declarations by qualified name.
     * @return array<string, true> - `publicproperty` for a verified public declaration, otherwise `reflectionproperty`.
     */
    private function propertyType(string $owner, ?Expr $property, array $classes): array
    {
        $class = str_starts_with($owner, 'target:') ? ($classes[substr($owner, 7)] ?? null) : null;
        if ($class !== null && $property instanceof Node\Scalar\String_) {
            if ($class->getProperty($property->value)?->isPublic()) {
                return ['publicproperty' => true];
            }
            // A promoted property is declared on a constructor parameter instead of a separate property node.
            foreach ($class->getMethod('__construct')->params ?? [] as $param) {
                if ($param->isPublic() && $param->var instanceof Expr\Variable && $param->var->name === $property->value) {
                    return ['publicproperty' => true];
                }
            }
        }
        return ['reflectionproperty' => true];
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

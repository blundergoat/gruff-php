<?php

declare(strict_types=1);

namespace GruffPhp\Rules\DeadCode;

use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Rules\Shared\CallableReferenceResolver;
use GruffPhp\Rules\Shared\NodeIndex;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Trait_;

/**
 * Reports private methods with no known calls in a class, trait or enum.
 * PHP can invoke magic methods implicitly, so the rule skips them.
 * Calls through another instance of the same class and callable arrays such as `[$this, 'm']` count as references.
 *
 * An unresolved call such as `$this->{$name}()` can reach any private method on that class, so the rule withholds warnings for its declarations.
 * A known call in another scanned file can also clear a warning for a method imported from a trait.
 *
 * @phpstan-type MethodCalls array{names: array<string, true>, hasDynamicCall: bool}
 */
final readonly class UnusedPrivateMethodRule implements RuleInterface
{
    /**
     * Stable rule identifier for unused private method findings.
     */
    public const ID = 'dead-code.unused-private-method';

    /**
     * Magic methods excluded because PHP calls them through language hooks.
     */
    private const MAGIC_METHODS = [
        '__construct', '__destruct', '__clone', '__toString', '__debugInfo',
        '__get', '__set', '__isset', '__unset', '__call', '__callStatic',
        '__invoke', '__sleep', '__wakeup', '__serialize', '__unserialize',
        '__set_state',
    ];

    /**
     * Describes the unused-private-method rule for the registry and reports.
     *
     * @return RuleDefinition - id, name, pillar, tier, and the default Warning severity callers apply to each finding.
     */
    public function definition(): RuleDefinition
    {


        return new RuleDefinition(
            id:              self::ID,
            name:            'Unused private method',
            pillar:          Pillar::DeadCode,
            tier:            RuleTier::V01,
            defaultSeverity: Severity::Warning,
            confidence:      Confidence::High,
            // Off unless a project sets `enabled: true`: calibration found it right on 4 of 38 judged findings, too few
            // to establish its precision floor, so it is off by default rather than deleted (ADR-034).
            isEnabledByDefault: false,
        );
    }

    /**
     * Checks local calls and records references to imported methods for the scan.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit to inspect.
     * @param RuleContext  $ruleContext  - Shares trait uses when the scan covers multiple files.
     *
     * @return list<Finding> - Unreferenced private methods, or an empty list if none qualify. Other scanned files can clear trait warnings.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $definition = $this->definition();
        $classLikes = NodeIndex::nodesOfAny($analysisUnit, [Class_::class, Trait_::class, Enum_::class]);
        $traitUsage = $ruleContext->traitUsage ?? new TraitMemberUsage();

        $findings = [];


        foreach ($classLikes as $classLike) {
            /** @var Class_|Trait_|Enum_ $classLike - Class, trait, or enum selected by NodeIndex. */
            $privateMethods = $this->privateMethods($classLike);


            // A consumer can call an imported private method without declaring any private methods of its own.
            if ($privateMethods === [] && $classLike->getTraitUses() === []) {
                continue;
            }

            $calls      = ['names' => [], 'hasDynamicCall' => false];
            $peers      = [];
            $namespace  = $classLike->getAttribute('parent');
            $imports    = $namespace instanceof Stmt\Namespace_ ? $namespace->stmts : $analysisUnit->statements;
            $ownerNames = $this->ownerTypeNames($classLike, $imports);
            $this->walkReceivers($classLike->stmts, $classLike, $peers, $calls, $ownerNames);

            // A computed call blocks local deletion advice. Literal calls still identify imported methods, regardless of their order.
            $traitUsage->references($classLike, $calls['names'], methods: true);
            if ($calls['hasDynamicCall'] || $privateMethods === []) {
                continue;
            }

            $findings = array_merge(
                $findings,
                $this->findingsForUnusedMethods(
                    analysisUnit:   $analysisUnit,
                    definition:     $definition,
                    classLike:      $classLike,
                    privateMethods: $privateMethods,
                    calledNames:    $calls['names'],
                    traitUsage:     $traitUsage,
                ),
            );
        }

        return $ruleContext->traitUsage === null ? TraitMemberUsage::resolve($findings, $traitUsage->facts()) : $findings;
    }

    /**
     * Collects private methods while excluding magic-method names that PHP may invoke implicitly.
     *
     * @param Class_|Trait_|Enum_ $classLike - Class-like declaration whose private methods are collected.
     *
     * @return array<string, Stmt\ClassMethod> - candidate private declarations keyed by method name; empty when the class-like declares none.
     */
    private function privateMethods(Class_|Trait_|Enum_ $classLike): array
    {
        $privateMethods = [];


        foreach ($classLike->stmts as $stmt) {

            if (!$stmt instanceof Stmt\ClassMethod || !$stmt->isPrivate()) {
                continue;
            }

            $name = $stmt->name->toString();
            // Skip magic-method names because PHP may invoke them without an explicit same-class call.
            if (!in_array($name, self::MAGIC_METHODS, true)) {
                $privateMethods[$name] = $stmt;
            }
        }

        return $privateMethods;
    }

    /**
     * Walk one statement list with its local receiver types. Nested classes are analysed separately.
     *
     * @param array<mixed>                       $nodes      - Sibling nodes or scalar fields from the parser.
     * @param Class_|Trait_|Enum_                $classLike  - Declaration whose private methods are candidates.
     * @param array<string, true>                $peers      - Variables explicitly typed as this class in the enclosing scope.
     * @param MethodCalls                        $calls      - Accumulates literal targets and tracks unresolved dispatch separately.
     * @param list<string>                       $ownerNames - Type names usable in local PHPDoc.
     * @param array{after:int, name:string}|null $capture    - When set, search later assignments in this scope for a by-reference capture.
     *
     * @return bool - False stops a by-reference capture search once the captured variable can hold a peer.
     */
    private function walkReceivers(array $nodes, Class_|Trait_|Enum_ $classLike, array &$peers, array &$calls, array $ownerNames, ?array $capture = null): bool
    {
        foreach ($nodes as $node) {
            if (!$this->inReceiverScope($node, $capture)) {
                continue;
            }
            $scope               = $node instanceof Node\FunctionLike ? $this->parameterScope($node, $classLike, $peers, $ownerNames) : $peers;
            $annotatedAssignment = $node instanceof Stmt\Expression && $node->expr instanceof Expr\Assign;
            // For an assignment, read the value before applying a PHPDoc type to the variable being written.
            if ($node instanceof Stmt && !$annotatedAssignment) {
                $this->applyLocalType($node, $ownerNames, $scope);
            }
            // Each arm starts with the receiver types known when execution reaches the condition.
            if ($this->hasAlternativePaths($node)) {
                if (!$this->walkConditionalReceivers($node, $classLike, $scope, $calls, $ownerNames, $capture)) {
                    return false;
                }
                $peers = $scope;
                continue;
            }

            // PHP resolves the receiver before its arguments. An argument that reassigns the receiver cannot change which method was called.
            if ($capture === null && !$this->recordCall($node, $classLike, $scope, $calls['names'])) {
                $calls['hasDynamicCall'] = true;
            }
            if (!$this->walkReceivers($this->children($node), $classLike, $scope, $calls, $ownerNames, $capture)) {
                return false;
            }
            // A new receiver type takes effect only after the right-hand side has been checked.
            if ($node instanceof Expr\Assign) {
                $this->updateAssignedPeer($node, $classLike, $scope);
            }
            // A local @var on the assignment describes the value available to later calls.
            if ($annotatedAssignment) {
                $this->applyLocalType($node, $ownerNames, $scope);
            }
            // A reference can observe this assignment even if a later one would overwrite it.
            if ($capture !== null && isset($scope[$capture['name']])) {
                return false;
            }
            $peers = $this->outgoingPeers($node, $peers, $scope);
        }

        return true;
    }

    /**
     * @param mixed                              $node    - Parser field under inspection.
     * @param array{after:int, name:string}|null $capture - Starting position for later assignments, when tracking a reference.
     * @phpstan-assert-if-true Node $node
     * @return bool - Whether this node can affect the current receiver search.
     */
    private function inReceiverScope(mixed $node, ?array $capture): bool
    {
        if (!$node instanceof Node || $node instanceof Stmt\ClassLike) {
            return false;
        }
        // Capture lookup starts with the bindings at declaration and never enters another callable.
        return $capture === null || ($node->getEndFilePos() > $capture['after'] && !$node instanceof Node\FunctionLike);
    }

    /**
     * @param Node                $node   - Completed expression, statement or nested callable.
     * @param array<string, true> $before - Receivers on entry.
     * @param array<string, true> $after  - Receivers at the end of this node.
     * @return array<string, true> - Bindings available to subsequent siblings.
     */
    private function outgoingPeers(Node $node, array $before, array $after): array
    {
        // A nested function has its own variables. A loop body may never run.
        if ($node instanceof Node\FunctionLike) {
            return $before;
        }
        return $node instanceof Stmt && !$node instanceof Stmt\Expression ? $before + $after : $after;
    }

    /**
     * Flatten direct AST children in declaration order for assignment and call tracking.
     * @param Node $node - Parent supplying ordered expression and statement fields.
     * @return list<Node> - Immediate child nodes in source traversal order.
     */
    private function children(Node $node): array
    {
        // PHP evaluates the update expressions after the first iteration of the loop body.
        if ($node instanceof Stmt\For_) {
            return array_values([...$node->init, ...$node->cond, ...$node->stmts, ...$node->loop]);
        }
        $children = [];
        // Visit expression fields in source order so an earlier assignment affects later calls.
        foreach ($node->getSubNodeNames() as $field) {
            $fieldNodes = $node->{$field};
            // A field can contain one expression or a list, including the argument list of a method call.
            foreach (is_array($fieldNodes) ? $fieldNodes : [$fieldNodes] as $child) {
                // Only parsed expressions and statements can supply evidence of a private method call.
                if ($child instanceof Node) {
                    $children[] = $child;
                }
            }
        }
        return $children;
    }

    /**
     * @param Node $node - Expression or statement to visit.
     * @phpstan-assert-if-true Stmt\If_|Expr\BinaryOp $node
     * @return bool - Whether a condition can skip a branch or right operand.
     */
    private function hasAlternativePaths(Node $node): bool
    {
        return $node instanceof Stmt\If_ || $node instanceof Expr\BinaryOp\BooleanAnd || $node instanceof Expr\BinaryOp\BooleanOr
            || $node instanceof Expr\BinaryOp\LogicalAnd || $node instanceof Expr\BinaryOp\LogicalOr || $node instanceof Expr\BinaryOp\Coalesce;
    }

    /**
     * Merge the receiver bindings available after the alternative arms.
     * @param Stmt\If_|Expr\BinaryOp             $node       - Branches or binary operands in evaluation order.
     * @param Class_|Trait_|Enum_                $classLike  - Owner of the private methods under review.
     * @param array<string, true>                $scope      - Receivers visible before and after the conditional.
     * @param MethodCalls                        $calls      - Calls from all possible branches of the consumer.
     * @param list<string>                       $ownerNames - PHPDoc names that identify the declaring class.
     * @param array{after:int, name:string}|null $capture    - Optional assignment search in the enclosing callable.
     * @return bool - False when a branch supplies a peer to the tracked capture.
     */
    private function walkConditionalReceivers(Stmt\If_|Expr\BinaryOp $node, Class_|Trait_|Enum_ $classLike, array &$scope, array &$calls, array $ownerNames, ?array $capture = null): bool
    {
        if ($node instanceof Expr\BinaryOp) {
            if (!$this->walkReceivers([$node->left], $classLike, $scope, $calls, $ownerNames, $capture)) {
                return false;
            }
            $left = $scope;
            if (!$this->walkReceivers([$node->right], $classLike, $scope, $calls, $ownerNames, $capture)) {
                return false;
            }
            $scope += $left;
            return true;
        }
        $merged = [];
        foreach ([$node, ...$node->elseifs] as $arm) {
            // The next condition sees earlier condition assignments, but never the corresponding body.
            if (!$this->walkReceivers([$arm->cond], $classLike, $scope, $calls, $ownerNames, $capture)) {
                return false;
            }
            $branch = $scope;
            if (!$this->walkReceivers($arm->stmts, $classLike, $branch, $calls, $ownerNames, $capture)) {
                return false;
            }
            $merged += $branch;
        }
        if ($node->else !== null && !$this->walkReceivers($node->else->stmts, $classLike, $scope, $calls, $ownerNames, $capture)) {
            return false;
        }
        $scope += $merged;
        return true;
    }

    /**
     * Rebinds a local variable after its assignment's right-hand side has been analysed.
     *
     * @param Expr\Assign         $assignment - Expression supplying the new value.
     * @param Stmt\ClassLike      $owner      - Class defining the candidate private methods.
     * @param array<string, true> $peers      - Receiver bindings for subsequent statements.
     *
     * @return void - Replaces the binding for a named variable.
     */
    private function updateAssignedPeer(Expr\Assign $assignment, Stmt\ClassLike $owner, array &$peers): void
    {
        if (!$assignment->var instanceof Expr\Variable || !is_string($assignment->var->name)) {
            return;
        }
        $name = $assignment->var->name;
        if ($this->isPeerReceiver($assignment->expr, $owner, $peers)) {
            $peers[$name] = true;
        } else {
            unset($peers[$name]);
        }
    }

    /**
     * Carries captured peers into closures and resolves parameter types in the new callable.
     *
     * @param Node\FunctionLike   $callable   - Callable introducing the variable bindings.
     * @param Class_|Trait_|Enum_ $owner      - Declaration against which type names resolve.
     * @param array<string, true> $outer      - Typed variables available for capture.
     * @param list<string>        $ownerNames - PHPDoc names for the declaring class.
     *
     * @return array<string, true> - Same-class variables visible inside this callable.
     */
    private function parameterScope(Node\FunctionLike $callable, Class_|Trait_|Enum_ $owner, array $outer, array $ownerNames): array
    {
        $scope = $callable instanceof Expr\ArrowFunction ? $outer : [];
        if ($callable instanceof Expr\Closure) {
            foreach ($callable->uses as $use) {
                $name = $use->var->name;
                // A closure can call a method on a captured peer, including one assigned after capture by reference.
                if (is_string($name) && (isset($outer[$name]) || ($use->byRef && $this->mayCapturePeer($callable, $name, $owner, $outer, $ownerNames)))) {
                    $scope[$name] = true;
                }
            }
        }
        foreach ($callable->getParams() as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                unset($scope[$param->var->name]);
                if (!$param->variadic && $this->isOwnType($param->type, $owner)) {
                    $scope[$param->var->name] = true;
                }
            }
        }

        return $scope;
    }

    /**
     * Check later assignments in the same callable for a by-reference capture.
     * @param Expr\Closure        $closure    - Closure that reads the captured variable.
     * @param string              $name       - Variable shared with the enclosing callable.
     * @param Class_|Trait_|Enum_ $owner      - Class in which that variable may hold a peer.
     * @param array<string, true> $peers      - Receivers already known at declaration time.
     * @param list<string>        $ownerNames - PHPDoc names for the declaring class.
     * @return bool - True when a later assignment can supply a peer.
     */
    private function mayCapturePeer(Expr\Closure $closure, string $name, Class_|Trait_|Enum_ $owner, array $peers, array $ownerNames): bool
    {
        $enclosing = $closure->getAttribute('parent');
        while ($enclosing instanceof Node && !$enclosing instanceof Node\FunctionLike) {
            $enclosing = $enclosing->getAttribute('parent');
        }
        // Without an enclosing callable the scan cannot attribute later assignments to this capture.
        if (!$enclosing instanceof Node\FunctionLike) {
            return false;
        }
        // Replay the enclosing scope with its ordinary branch merges. Stop when this reference can receive a peer.
        $ignoredCalls = ['names' => [], 'hasDynamicCall' => false];
        $capture      = ['after' => $closure->getEndFilePos(), 'name' => $name];
        return !$this->walkReceivers($enclosing->getStmts() ?? [], $owner, $peers, $ignoredCalls, $ownerNames, $capture);
    }

    /**
     * Collect the lexical class names and imports that identify a peer in a PHPDoc tag.
     * @param Stmt\ClassLike $owner      - Declaration whose type is being tracked.
     * @param array<Stmt>    $statements - Statements in the declaration's namespace.
     * @return list<string> - Lowercase names that resolve to the owner.
     */
    private function ownerTypeNames(Stmt\ClassLike $owner, array $statements): array
    {
        $names = ['self', 'static'];
        // An anonymous class can still be named by self or static in a local PHPDoc.
        if ($owner->name === null) {
            return $names;
        }
        $full    = strtolower(($owner->namespacedName ?? $owner->name)->toString());
        $names[] = $owner->name->toLowerString();
        $names[] = '\\' . $full;
        // Read imports in the declaration’s own namespace so local @var annotations can identify same-class receivers.
        foreach ($statements as $statement) {
            // Only an import declaration can introduce an alias for the class.
            if (!$statement instanceof Stmt\Use_ && !$statement instanceof Stmt\GroupUse) {
                continue;
            }
            // A group use can introduce several names, each with its own alias.
            foreach ($statement->uses as $import) {
                $type   = $import->type ?: $statement->type;
                $prefix = $statement instanceof Stmt\GroupUse ? $statement->prefix->toString() . '\\' : '';
                // Only a class import resolving to this owner makes its alias a same-class receiver.
                if ($type === Stmt\Use_::TYPE_NORMAL && strtolower($prefix . $import->name->toString()) === $full) {
                    $names[] = $import->getAlias()->toLowerString();
                }
            }
        }
        return $names;
    }

    /**
     * Reads a named @var annotation on a local declaration or its use.
     *
     * @param Stmt                $statement - Statement carrying the PHPDoc.
     * @param list<string>        $names     - Class whose short and fully qualified names may appear in the tag.
     * @param array<string, true> $peers     - Variable bindings to update.
     *
     * @return void - Updates only the annotated variable.
     */
    private function applyLocalType(Stmt $statement, array $names, array &$peers): void
    {
        $doc = $statement->getDocComment();
        // Read a PHPDoc @var tag with a type and variable name, excluding prose that only mentions the tag.
        if ($doc === null || preg_match('/(?:^|\*)\s*@var\s+(\S+)\s+\$(\w+)\b/', $doc->getText(), $tag) !== 1) {
            return;
        }

        $type = strtolower($tag[1]);
        unset($peers[$tag[2]]);
        if (in_array($type, $names, true)) {
            $peers[$tag[2]] = true;
        }
    }

    /**
     * Collects one private call or callable reference and detects unresolved dispatch.
     *
     * @param Node                $node        - Expression or statement in the declaring class.
     * @param Class_|Trait_|Enum_ $owner       - Owner of the candidate private methods.
     * @param array<string, true> $peers       - Same-class variables in this scope.
     * @param array<string, true> $calledNames - Receives case-insensitive method names.
     *
     * @return bool - False when all private methods must be retained.
     */
    private function recordCall(Node $node, Class_|Trait_|Enum_ $owner, array $peers, array &$calledNames): bool
    {
        if ((($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall)
                && $this->isPeerReceiver($node->var, $owner, $peers))
            || ($node instanceof Expr\StaticCall && ($node->class instanceof Expr
                ? $this->isPeerReceiver($node->class, $owner, $peers)
                : $this->isOwnType($node->class, $owner)))
        ) {
            if (!$node->name instanceof Node\Identifier && !$node->name instanceof Node\Scalar\String_) {
                return false;
            }
            $name                           = $node->name instanceof Node\Identifier ? $node->name->toString() : $node->name->value;
            $calledNames[strtolower($name)] = true;
        } elseif ($node instanceof Expr\Array_) {
            $parts = CallableReferenceResolver::callableArrayExpressions($node);
            if ($parts !== null && (CallableReferenceResolver::isSameClassCallableTarget($parts['target'], $owner)
                    || $this->isPeerReceiver($parts['target'], $owner, $peers))) {
                if (!$parts['method'] instanceof Node\Scalar\String_) {
                    return false;
                }
                $calledNames[strtolower($parts['method']->value)] = true;
            }
        }

        return true;
    }

    /**
     * Checks the declared type of a variable or property used as a method receiver.
     *
     * @param Expr                $receiver - Object expression on the left of a method call.
     * @param Stmt\ClassLike      $owner    - Declaration holding the private method.
     * @param array<string, true> $peers    - Same-class variables visible at the call.
     *
     * @return bool - True when this class supplies the receiver type.
     */
    private function isPeerReceiver(Expr $receiver, Stmt\ClassLike $owner, array $peers): bool
    {
        if ($receiver instanceof Expr\New_) {
            return $this->isOwnType($receiver->class, $owner);
        }
        // Cloning or assigning a same-class object preserves its ability to call the owner’s private methods.
        if ($receiver instanceof Expr\Clone_ || $receiver instanceof Expr\Assign) {
            return $this->isPeerReceiver($receiver->expr, $owner, $peers);
        }
        if ($receiver instanceof Expr\Variable) {
            return is_string($receiver->name) && ($receiver->name === 'this' || isset($peers[$receiver->name]));
        }
        if ($receiver instanceof Expr\StaticPropertyFetch && $receiver->name instanceof Node\VarLikeIdentifier
            && $this->isOwnType($receiver->class, $owner)
        ) {
            $property = $receiver->name->toString();
        } elseif (($receiver instanceof Expr\PropertyFetch || $receiver instanceof Expr\NullsafePropertyFetch)
            && $receiver->name instanceof Node\Identifier && $this->isPeerReceiver($receiver->var, $owner, $peers)
        ) {
            $property = $receiver->name->toString();
        } else {
            return false;
        }

        $declared = $owner->getProperty($property);
        if ($declared !== null) {
            return $this->isOwnType($declared->type, $owner);
        }
        foreach ($owner->getMethod('__construct')->params ?? [] as $param) {
            if ($param->isPromoted() && $param->var instanceof Expr\Variable && $param->var->name === $property) {
                return $this->isOwnType($param->type, $owner);
            }
        }

        return false;
    }

    /**
     * Matches lexical class tokens and names resolved by the parser, including imported aliases.
     *
     * @param Node|null      $type  - Declared type or static call target.
     * @param Stmt\ClassLike $owner - Lexical class, trait or enum.
     *
     * @return bool - True for this class, including its nullable spelling.
     */
    private function isOwnType(?Node $type, Stmt\ClassLike $owner): bool
    {
        if ($type instanceof Node\NullableType) {
            $type = $type->type;
        }
        // A union can include this class alongside null or another possible receiver type.
        if ($type instanceof Node\UnionType) {
            // Check each alternative before declaring a private method unused.
            foreach ($type->types as $member) {
                // One possible same-class receiver is enough to keep the call under consideration.
                if ($this->isOwnType($member, $owner)) {
                    return true;
                }
            }
            return false;
        }
        if (!$type instanceof Node\Name) {
            return false;
        }
        if ($type->isSpecialClassName()) {
            return $type->toLowerString() !== 'parent';
        }
        $resolved = $type->getAttribute('resolvedName', $type);

        return $resolved instanceof Node\Name && isset($owner->namespacedName)
            && $resolved->toLowerString() === $owner->namespacedName->toLowerString();
    }

    /**
     * Builds one finding per private method whose name never appears among the observed calls.
     *
     * @param AnalysisUnit                    $analysisUnit   - Supplies the finding path; method nodes supply line spans.
     * @param RuleDefinition                  $definition     - Supplies the rule id, severity, pillar, and tier copied into every finding.
     * @param Class_|Trait_|Enum_             $classLike      - Owner whose name prefixes each reported private method symbol.
     * @param array<string, Stmt\ClassMethod> $privateMethods - Candidate private methods keyed by name.
     * @param array<string, true>             $calledNames    - Private method names observed in calls within the class-like scope.
     * @param TraitMemberUsage                $traitUsage     - Pending trait findings for the scanned files.
     *
     * @return list<Finding> - one finding per private method whose name never appears in $calledNames; empty when all are used.
     */
    private function findingsForUnusedMethods(
        AnalysisUnit        $analysisUnit,
        RuleDefinition      $definition,
        Class_|Trait_|Enum_ $classLike,
        array               $privateMethods,
        array               $calledNames,
        TraitMemberUsage    $traitUsage,
    ): array {
        $findings  = [];
        $className = $this->resolveClassName($classLike);


        foreach ($privateMethods as $name => $classMethod) {

            if (isset($calledNames[strtolower($name)])) {
                continue;
            }

            $symbol  = sprintf('%s::%s()', $className, $name);
            $finding = new Finding(
                ruleId:      $definition->id,
                message:     sprintf('Private method %s is never called.', $symbol),
                filePath:    $analysisUnit->file->displayPath,
                line:        $classMethod->getStartLine(),
                severity:    $definition->defaultSeverity,
                pillar:      $definition->pillar,
                tier:        $definition->tier,
                confidence:  $definition->confidence,
                endLine:     $classMethod->getEndLine() > 0 ? $classMethod->getEndLine() : null,
                symbol:      $symbol,
                remediation: 'Remove the unused private method.',
            );
            $findings[] = $finding;
            if ($classLike instanceof Trait_) {
                $traitUsage->candidate($classLike, strtolower($name) . '()', $finding);
            }
        }

        return $findings;
    }

    /**
     * Returns a display name for the class-like, using a stable placeholder when it is unnamed.
     *
     * @param Class_|Trait_|Enum_ $node - Class-like declaration whose display symbol is needed for finding text.
     *
     * @return string - Declared class/trait/enum name, or a `class@anonymous`/`unknown@line` placeholder when unnamed.
     */
    private function resolveClassName(Node $node): string
    {
        if ($node instanceof Class_) {
            // Anonymous classes have no name node, so fall back to a stable placeholder.
            return $node->name?->toString() ?? 'class@anonymous';
        }

        // Traits and enums are always named; the line-tagged fallback only guards against malformed input.
        return $node->name?->toString() ?? sprintf('unknown@%d', $node->getStartLine());
    }
}

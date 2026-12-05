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
 * Flags a private method that nothing inside its own class-like ever calls, so the user can delete
 * genuinely dead helpers.
 *
 * Runs per file: for each class, trait, or enum it collects the private methods (skipping magic methods
 * PHP calls through language hooks) and references from the class, including calls through typed
 * peers and callable arrays such as `[$this, 'm']`. If the class holds a
 * computed dispatch it cannot resolve (`$this->{$name}()`), any private method might be the target, so
 * the whole class is skipped to keep findings safe.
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
            // Off unless a project sets `enabled: true`: precision-floor M02 found it right on 4 of 38 judged findings, too few
            // to establish its precision floor, so it is off by default rather than deleted (ADR-034).
            isEnabledByDefault: false,
        );
    }

    /**
     * Reports each private method that no in-scope call reaches, class by class.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit to inspect.
     * @param RuleContext  $ruleContext - Unused; the rule interface requires it, and this rule reads no options or project root.
     *
     * @return list<Finding> - one finding per private method unreferenced in its class-like; empty when none are dead.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $definition = $this->definition();
        $classLikes = NodeIndex::nodesOfAny($analysisUnit, [Class_::class, Trait_::class, Enum_::class]);

        $findings = [];


        foreach ($classLikes as $classLike) {
            /** @var Class_|Trait_|Enum_ $classLike - Class, trait, or enum selected by NodeIndex. */
            $privateMethods = $this->privateMethods($classLike);


            if ($privateMethods === []) {
                continue;
            }

            // Computed same-class dispatch may reach any private method here, so telling the user to
            // delete one would be unsafe advice; accepted trade-off: skip this whole class-like.
            $calledNames = [];
            if (!$this->collectPrivateCalls($classLike->stmts, $classLike, [], $calledNames)) {
                continue;
            }

            $findings    = array_merge(
                $findings,
                $this->findingsForUnusedMethods(
                    analysisUnit:   $analysisUnit,
                    definition:     $definition,
                    classLike:      $classLike,
                    privateMethods: $privateMethods,
                    calledNames:    $calledNames,
                ),
            );
        }

        return $findings;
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
     * @param array<mixed> $nodes - Sibling nodes or scalar fields from the parser.
     * @param Class_|Trait_|Enum_ $classLike - Declaration whose private methods are candidates.
     * @param array<string, true> $peers - Variables explicitly typed as this class in the enclosing scope.
     * @param array<string, true> $calledNames - Accumulates literal targets, folded like PHP method names.
     *
     * @return bool - False when a computed method name could reach any candidate.
     */
    private function collectPrivateCalls(array $nodes, Class_|Trait_|Enum_ $classLike, array $peers, array &$calledNames): bool
    {
        foreach ($nodes as $node) {
            if (!$node instanceof Node || $node instanceof Stmt\ClassLike) {
                continue;
            }

            $scope = $peers;
            $assignment = $node instanceof Stmt\Expression && $node->expr instanceof Expr\Assign ? $node->expr : null;
            if ($node instanceof Node\FunctionLike) {
                $scope = $this->parameterScope($node, $classLike, $peers);
            } elseif ($node instanceof Stmt && $assignment === null) {
                $this->applyLocalType($node, $classLike, $scope);
            }

            if (!$this->recordCall($node, $classLike, $scope, $calledNames)) {
                return false;
            }

            foreach ($node->getSubNodeNames() as $field) {
                $child = $node->{$field};
                if (($child instanceof Node || is_array($child))
                    && !$this->collectPrivateCalls(is_array($child) ? $child : [$child], $classLike, $scope, $calledNames)
                ) {
                    return false;
                }
            }

            if ($node instanceof Stmt && $assignment !== null) {
                $this->updateAssignedPeer($node, $assignment, $classLike, $peers);
            }
        }

        return true;
    }

    /**
     * Rebinds a local variable after its assignment's right-hand side has been analysed.
     *
     * @param Stmt $statement - Statement that may explicitly annotate the result.
     * @param Expr\Assign $assignment - Expression supplying the new value.
     * @param Stmt\ClassLike $owner - Class defining the candidate private methods.
     * @param array<string, true> $peers - Receiver bindings for subsequent statements.
     *
     * @return void - Replaces the binding for a named variable.
     */
    private function updateAssignedPeer(Stmt $statement, Expr\Assign $assignment, Stmt\ClassLike $owner, array &$peers): void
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
        $this->applyLocalType($statement, $owner, $peers);
    }

    /**
     * Carries captured peers into closures and resolves parameter types in the new callable.
     *
     * @param Node\FunctionLike $callable - Callable introducing the variable bindings.
     * @param Stmt\ClassLike $owner - Declaration against which type names resolve.
     * @param array<string, true> $outer - Typed variables available for capture.
     *
     * @return array<string, true> - Same-class variables visible inside this callable.
     */
    private function parameterScope(Node\FunctionLike $callable, Stmt\ClassLike $owner, array $outer): array
    {
        $scope = $callable instanceof Expr\ArrowFunction ? $outer : [];
        if ($callable instanceof Expr\Closure) {
            foreach ($callable->uses as $use) {
                $name = $use->var->name;
                if (is_string($name) && isset($outer[$name])) {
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
     * Reads a named @var annotation on a local declaration or its use.
     *
     * @param Stmt $statement - Statement carrying the PHPDoc.
     * @param Stmt\ClassLike $owner - Class whose short and fully qualified names may appear in the tag.
     * @param array<string, true> $peers - Variable bindings to update.
     *
     * @return void - Updates only the annotated variable.
     */
    private function applyLocalType(Stmt $statement, Stmt\ClassLike $owner, array &$peers): void
    {
        $doc = $statement->getDocComment();
        // Read a PHPDoc @var tag with a type and variable name, excluding prose that only mentions the tag.
        if ($doc === null || preg_match('/(?:^|\*)\s*@var\s+(\S+)\s+\$(\w+)\b/', $doc->getText(), $tag) !== 1) {
            return;
        }

        $type = strtolower($tag[1]);
        $names = ['self', 'static'];
        if ($owner->name !== null) {
            $names[] = $owner->name->toLowerString();
            $names[] = '\\' . strtolower(($owner->namespacedName ?? $owner->name)->toString());
        }

        unset($peers[$tag[2]]);
        if (in_array($type, $names, true)) {
            $peers[$tag[2]] = true;
        }
    }

    /**
     * Collects one private call or callable reference and detects unresolved dispatch.
     *
     * @param Node $node - Expression or statement in the declaring class.
     * @param Class_|Trait_|Enum_ $owner - Owner of the candidate private methods.
     * @param array<string, true> $peers - Same-class variables in this scope.
     * @param array<string, true> $calledNames - Receives case-insensitive method names.
     *
     * @return bool - False when all private methods must be retained.
     */
    private function recordCall(Node $node, Class_|Trait_|Enum_ $owner, array $peers, array &$calledNames): bool
    {
        if ((($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall)
                && $this->isPeerReceiver($node->var, $owner, $peers))
            || ($node instanceof Expr\StaticCall && $this->isOwnType($node->class, $owner))
        ) {
            if (!$node->name instanceof Node\Identifier && !$node->name instanceof Node\Scalar\String_) {
                return false;
            }
            $name = $node->name instanceof Node\Identifier ? $node->name->toString() : $node->name->value;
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
     * @param Expr $receiver - Object expression on the left of a method call.
     * @param Stmt\ClassLike $owner - Declaration holding the private method.
     * @param array<string, true> $peers - Same-class variables visible at the call.
     *
     * @return bool - True when this class supplies the receiver type.
     */
    private function isPeerReceiver(Expr $receiver, Stmt\ClassLike $owner, array $peers): bool
    {
        if ($receiver instanceof Expr\New_) {
            return $this->isOwnType($receiver->class, $owner);
        }
        if ($receiver instanceof Expr\Clone_) {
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
     * @param Node|null $type - Declared type or static call target.
     * @param Stmt\ClassLike $owner - Lexical class, trait or enum.
     *
     * @return bool - True for this class, including its nullable spelling.
     */
    private function isOwnType(?Node $type, Stmt\ClassLike $owner): bool
    {
        if ($type instanceof Node\NullableType) {
            $type = $type->type;
        }
        if (!$type instanceof Node\Name) {
            return false;
        }
        if ($type->isSpecialClassName()) {
            return $type->toLowerString() !== 'parent';
        }
        $resolved = $type->getAttribute('resolvedName', $type);

        return $resolved instanceof Node\Name && $owner->namespacedName !== null
            && $resolved->toLowerString() === $owner->namespacedName->toLowerString();
    }

    /**
     * Builds one finding per private method whose name never appears among the observed calls.
     *
     * @param AnalysisUnit                    $analysisUnit - Supplies the finding path; method nodes supply line spans.
     * @param RuleDefinition                  $definition - Supplies the rule id, severity, pillar, and tier copied into every finding.
     * @param Class_|Trait_|Enum_             $classLike - Owner whose name prefixes each reported private method symbol.
     * @param array<string, Stmt\ClassMethod> $privateMethods - Candidate private methods keyed by name.
     * @param array<string, true>             $calledNames - Private method names observed in calls within the class-like scope.
     *
     * @return list<Finding> - one finding per private method whose name never appears in $calledNames; empty when all are used.
     */
    private function findingsForUnusedMethods(
        AnalysisUnit        $analysisUnit,
        RuleDefinition      $definition,
        Class_|Trait_|Enum_ $classLike,
        array               $privateMethods,
        array               $calledNames,
    ): array {
        $findings  = [];
        $className = $this->resolveClassName($classLike);


        foreach ($privateMethods as $name => $classMethod) {

            if (isset($calledNames[strtolower($name)])) {
                continue;
            }

            $symbol     = sprintf('%s::%s()', $className, $name);
            $findings[] = new Finding(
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

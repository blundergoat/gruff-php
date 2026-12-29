<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Modernisation;

use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Engine\Project\ComposerRequirements;
use GruffPhp\Rules\Security\SecurityNodeHelper;
use GruffPhp\Rules\Shared\NodeIndex;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Flags a property that is only ever assigned once, in the constructor of a final class, so the user can
 * consider marking it `readonly` and letting the engine enforce that immutability.
 *
 * Runs per file on PHP 8.1+ targets, and only on a final, non-readonly class with no parent and no traits.
 * A project whose composer.json still allows an older PHP is skipped, because `readonly` is a syntax error there.
 *
 * Within that shape it reports each typed property the constructor assigns once and nothing else in the class changes.
 * Advisory only, because reflection or hydration may still rely on mutability, so gruff-php suggests rather than gates.
 */
final readonly class ReadonlyPropertyCandidateRule implements RuleInterface
{
    /**
     * Stable rule identifier for readonly property candidate findings.
     */
    public const ID = 'modernisation.readonly-property-candidate';

    /**
     * PHP version that introduced the `readonly` modifier.
     */
    private const REQUIRED_PHP = 8.1;

    /**
     * Takes the reader for the project's oldest supported PHP version.
     *
     * @param ComposerRequirements $composerRequirements - Reads composer.json once per project root.
     */
    public function __construct(private ComposerRequirements $composerRequirements = new ComposerRequirements())
    {
    }

    /**
     * Describes the readonly-property-candidate rule for the registry and reports.
     *
     * @return RuleDefinition - Rule metadata and defaults (advisory severity, medium confidence).
     */
    public function definition(): RuleDefinition
    {
        return new RuleDefinition(
            id:              self::ID,
            name:            'Readonly property candidate',
            pillar:          Pillar::Modernisation,
            tier:            RuleTier::V01,
            defaultSeverity: Severity::Advisory,
            confidence:      Confidence::Medium,
            falsePositiveShapes: [
                [
                    'shape'      => 'A property written after construction through a dynamic name ($this->$field = ...) or by reflection, as a hydrator or ORM does.',
                    'mitigation' => 'Only statically named assignments and unsets count as late writes, so confirm no dynamic or reflective write exists before applying readonly.',
                ],
                [
                    'shape'      => 'A property mutated only by being passed to a function by reference, such as sort($this->items).',
                    'mitigation' => 'A by-reference mutation produces no assignment node and stays invisible here, so check for one before applying readonly.',
                ],
            ],
        );
    }

    /**
     * Reports constructor-only properties that pass this rule's readonly-candidate checks.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit to inspect.
     * @param RuleContext  $ruleContext - Rule context supplying the target PHP version and the project root.
     *
     * @return list<Finding> - One finding per readonly candidate; empty on pre-8.1 targets or when no property qualifies.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        // The configured default is newer than some libraries support, so composer.json can lower it.
        $oldestPhp = $this->composerRequirements->lowestVersion($ruleContext->projectRoot, 'php') ?? self::REQUIRED_PHP;
        if ($oldestPhp < self::REQUIRED_PHP || !ModernisationNodeHelper::supportsPhp($ruleContext, self::REQUIRED_PHP)) {
            return [];
        }

        $findings = [];


        foreach (NodeIndex::nodesOf($analysisUnit, Stmt\Class_::class) as $class) {
            array_push($findings, ...$this->classFindings($analysisUnit, $class));
        }

        return $findings;
    }

    /**
     * Builds the readonly-candidate findings for one eligible final class.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit used to anchor finding paths.
     * @param Stmt\Class_  $class - Class declaration being inspected.
     *
     * @return list<Finding> - Property findings for declarations that pass this rule's assignment checks.
     */
    private function classFindings(AnalysisUnit $analysisUnit, Stmt\Class_ $class): array
    {
        // Only final, non-readonly classes without a parent or traits are eligible for property suggestions.
        if (!$this->isEligibleClass($class)) {
            return [];
        }

        $constructorWrites = $this->writesPerRun($class->getMethod('__construct')->stmts ?? []);
        $otherWrites       = $this->writesReadonlyForbids($class);
        $findings          = [];


        foreach ($class->getProperties() as $property) {

            if ($property->isStatic() || $property->isReadonly() || $property->type === null) {
                continue;
            }

            // One declaration can name several properties, so check each separately.
            foreach ($property->props as $propertyProperty) {
                $name = $propertyProperty->name->toString();
                // A default value, a write readonly forbids, or a second constructor write rules the property out.
                if ($propertyProperty->default === null && !isset($otherWrites[$name]) && ($constructorWrites[$name] ?? 0) === 1) {
                    $findings[] = $this->propertyFinding($analysisUnit, $propertyProperty, $name);
                }
            }
        }

        return $findings;
    }

    /**
     * Reports whether a class shape is eligible for property-level readonly suggestions.
     *
     * @param Stmt\Class_ $class - Class tested for finality, readonly status, inheritance, and trait use.
     *
     * @return bool - true when the class is final, non-readonly, has no parent, and uses no traits
     */
    private function isEligibleClass(Stmt\Class_ $class): bool
    {
        return $class->isFinal()
            && !$class->isReadonly()
            && $class->extends === null
            && $class->getTraitUses() === [];
    }

    /**
     * Builds a readonly-candidate finding for one property.
     *
     * @param AnalysisUnit          $analysisUnit     - Parsed unit used to anchor finding paths.
     * @param Stmt\PropertyProperty $propertyProperty - Single property declaration inside a property statement.
     * @param string                $name             - Property name without the dollar sign.
     *
     * @return Finding - Advisory candidate naming the property and the PHP version readonly needs.
     */
    private function propertyFinding(AnalysisUnit $analysisUnit, Stmt\PropertyProperty $propertyProperty, string $name): Finding
    {
        return new Finding(
            ruleId:      self::ID,
            message:     sprintf('Property $%s is only assigned in a final class constructor and may be a readonly candidate.', $name),
            filePath:    $analysisUnit->file->displayPath,
            line:        $propertyProperty->getStartLine(),
            severity:    Severity::Advisory,
            pillar:      Pillar::Modernisation,
            tier:        RuleTier::V01,
            confidence:  Confidence::Medium,
            remediation: 'Consider readonly only after confirming no reflection, hydration, or late assignment contract depends on mutability; gruff-php reports only.',
            metadata:    [
                'property' => $name,
                'requiresPhp' => self::REQUIRED_PHP,
            ],
        );
    }

    /**
     * Counts the plain `$this->prop = ...` writes that one run of the constructor can reach.
     * The branches of an `if` exclude each other. A loop body or a closure can run more than once, so it counts twice.
     *
     * @param array<mixed> $nodes - Constructor statements, or the children of a node inside them.
     *
     * @return array<string, int> - Largest number of writes on one path, by property name; readonly allows exactly one.
     */
    private function writesPerRun(array $nodes): array
    {
        $writes = [];

        foreach ($nodes as $node) {
            if (!$node instanceof Node) {
                continue;
            }

            if ($node instanceof Stmt\If_) {
                $conditions = $this->writesPerRun([$node->cond, ...array_column($node->elseifs, 'cond')]);
                $writes     = self::added(self::added($writes, $conditions), $this->writesPerBranch($node));
                continue;
            }

            $nested = [];
            foreach ($node->getSubNodeNames() as $field) {
                $child  = $node->{$field};
                $nested = self::added($nested, $this->writesPerRun(is_array($child) ? $child : [$child]));
            }
            $canRepeat = $node instanceof Stmt\Foreach_ || $node instanceof Stmt\For_ || $node instanceof Stmt\While_
                || $node instanceof Stmt\Do_ || $node instanceof Node\FunctionLike;
            $writes = self::added($writes, $canRepeat ? self::added($nested, $nested) : $nested);

            if ($node instanceof Expr\Assign && ModernisationNodeHelper::isThisPropertyFetch($node->var)) {
                $writes = self::added($writes, [(string)ModernisationNodeHelper::propertyFetchName($node->var) => 1]);
            }
        }

        return $writes;
    }

    /**
     * Counts the writes of an `if` chain, where only one branch runs.
     *
     * @param Stmt\If_ $if - Chain with its `elseif` and `else` parts.
     *
     * @return array<string, int> - Largest number of writes in any one branch, by property name.
     */
    private function writesPerBranch(Stmt\If_ $if): array
    {
        $most = [];

        foreach ([$if->stmts, $if->else->stmts ?? [], ...array_column($if->elseifs, 'stmts')] as $branch) {
            foreach ($this->writesPerRun($branch) as $name => $count) {
                $most[$name] = max($most[$name] ?? 0, $count);
            }
        }

        return $most;
    }

    /**
     * Adds up the writes of two pieces of code that both run.
     *
     * @param array<string, int> $writes - Writes of the first piece by property name.
     * @param array<string, int> $more   - Writes of the second piece.
     *
     * @return array<string, int> - Sums by property name.
     */
    private static function added(array $writes, array $more): array
    {
        foreach ($more as $name => $count) {
            $writes[$name] = ($writes[$name] ?? 0) + $count;
        }

        return $writes;
    }

    /**
     * Collects the properties that the class writes in a way PHP rejects on a readonly property.
     * Outside the constructor that is every write. Inside it, only a plain `$this->prop = ...` is allowed.
     *
     * @param Stmt\Class_ $class - Final class whose methods are scanned.
     *
     * @return array<string, true> - Property names that cannot become readonly.
     */
    private function writesReadonlyForbids(Stmt\Class_ $class): array
    {
        $names = [];

        foreach ($class->getMethods() as $method) {
            $isConstructor = $method->name->toLowerString() === '__construct';

            foreach ((new NodeFinder())->find($method->stmts ?? [], static fn (Node $node): bool => true) as $node) {
                if ($isConstructor && $node instanceof Expr\Assign && ModernisationNodeHelper::isThisPropertyFetch($node->var)) {
                    continue;
                }
                foreach ($this->writeTargets($node, $class) as $target) {
                    // `$this->items[] = $x` changes the property behind the offset.
                    while ($target instanceof Expr\ArrayDimFetch) {
                        $target = $target->var;
                    }
                    // A copy is written through its own variable, as in `$copy = clone $this; $copy->name = $name;`.
                    if ($target instanceof Expr\PropertyFetch && $target->var instanceof Expr\Variable && $target->name instanceof Node\Identifier) {
                        $names[$target->name->toString()] = true;
                    }
                }
            }
        }

        return $names;
    }

    /**
     * Lists the expressions a node writes to or turns into a reference.
     *
     * @param Node        $node  - Any node inside a method body.
     * @param Stmt\Class_ $class - Class whose own by-reference parameters are known.
     *
     * @return list<Expr|null> - Written expressions; empty for a node that only reads.
     */
    private function writeTargets(Node $node, Stmt\Class_ $class): array
    {
        return match (true) {
            $node instanceof Expr\Assign, $node instanceof Expr\AssignOp,
            $node instanceof Expr\PreInc, $node instanceof Expr\PostInc,
            $node instanceof Expr\PreDec, $node instanceof Expr\PostDec => $this->destructured($node->var),
            $node instanceof Expr\AssignRef => [$node->var, $node->expr],
            $node instanceof Node\ArrayItem && $node->byRef => [$node->value],
            $node instanceof Stmt\Unset_ => array_values($node->vars),
            $node instanceof Stmt\Foreach_ => [...$this->destructured($node->valueVar), $node->keyVar, $node->byRef ? $node->expr : null],
            $node instanceof Expr\FuncCall, $node instanceof Expr\MethodCall, $node instanceof Expr\StaticCall => $this->referenceArguments($node, $class),
            default => [],
        };
    }

    /**
     * Splits `[$this->x, $this->y] = ...` into its targets.
     *
     * @param Expr $target - Left side of an assignment, or a foreach value.
     *
     * @return list<Expr> - Each written expression, or the target itself when it is not a list.
     */
    private function destructured(Expr $target): array
    {
        if (!$target instanceof Expr\List_ && !$target instanceof Expr\Array_) {
            return [$target];
        }

        $targets = [];
        foreach ($target->items as $item) {
            array_push($targets, ...($item === null ? [] : $this->destructured($item->value)));
        }

        return $targets;
    }

    /**
     * Finds arguments passed by reference to a PHP function, such as `sort($this->items)`, or to a method of this class.
     *
     * @param Expr\FuncCall|Expr\MethodCall|Expr\StaticCall $call  - Call whose signature may be known.
     * @param Stmt\Class_                                    $class - Class whose own methods are looked up.
     *
     * @return list<Expr> - Arguments the callee can change; empty when the signature is unknown.
     */
    private function referenceArguments(Expr\FuncCall|Expr\MethodCall|Expr\StaticCall $call, Stmt\Class_ $class): array
    {
        $byReference = [];

        if (!$call instanceof Expr\FuncCall) {
            $method      = $call->name instanceof Node\Identifier ? $class->getMethod($call->name->toString()) : null;
            $byReference = array_map(static fn (Node\Param $parameter): bool => $parameter->byRef, $method->params ?? []);
        } elseif (function_exists($name = SecurityNodeHelper::globalFunctionName($call) ?? '')) {
            $signature   = new \ReflectionFunction($name);
            $byReference = array_map(
                static fn (\ReflectionParameter $parameter): bool => $parameter->isPassedByReference(),
                // Only PHP's own signatures hold for the scanned project; other loaded functions belong to the analyser.
                $signature->isInternal() ? $signature->getParameters() : [],
            );
        }

        $arguments = [];
        foreach (array_keys(array_filter($byReference)) as $index) {
            $argument = SecurityNodeHelper::argumentValue(array_values($call->args), $index);
            array_push($arguments, ...($argument === null ? [] : [$argument]));
        }

        return $arguments;
    }
}

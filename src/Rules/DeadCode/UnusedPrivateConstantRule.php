<?php

declare(strict_types=1);

namespace GruffPhp\Rules\DeadCode;

use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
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
use PhpParser\NodeFinder;

/**
 * Reports a private class constant that nothing in its own class, trait or enum reads, so the user can delete dead declarations.
 *
 * Runs once per analysed file. A read counts when it sits in the declaring body or in a trait that body uses, declared in the same file.
 * Used traits are followed through their own trait uses.
 * A dynamic fetch such as `self::{$name}`, or a used trait that is missing from the file or declared twice, leaves the class unreported.
 */
final class UnusedPrivateConstantRule implements RuleInterface
{
    /**
     * Stable rule identifier for unused private constant findings.
     */
    public const ID = 'dead-code.unused-private-constant';

    /**
     * Describes the unused-private-constant rule for the registry and reports.
     *
     * @return RuleDefinition - id, name, pillar, tier, and the default Warning severity callers apply to each finding.
     */
    public function definition(): RuleDefinition
    {

        return new RuleDefinition(
            id:              self::ID,
            name:            'Unused private constant',
            pillar:          Pillar::DeadCode,
            tier:            RuleTier::V01,
            defaultSeverity: Severity::Warning,
            confidence:      Confidence::High,
        );
    }

    /**
     * Reports each private constant that no read reaches in its own class, trait or enum, or in the same-file traits it uses.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file containing the declarations and reads.
     * @param RuleContext $ruleContext - Unused because the rule has no options.
     *
     * @return list<Finding> - One finding per unread private constant; a class with a dynamic fetch or unresolved trait reports none.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        // Index this file's traits by lowercase name; a name declared twice maps to null, so classes using it go unreported.
        $traits = [];
        foreach (NodeIndex::nodesOf($analysisUnit, Trait_::class) as $trait) {
            $name = $trait->namespacedName ?? $trait->name;
            if ($name !== null) {
                $key = $name->toLowerString();
                $traits[$key] = array_key_exists($key, $traits) ? null : $trait;
            }
        }

        $definition = $this->definition();
        $findings = [];
        foreach (NodeIndex::nodesOfAny($analysisUnit, [Class_::class, Trait_::class, Enum_::class]) as $classLike) {
            if (!$classLike instanceof Class_ && !$classLike instanceof Trait_ && !$classLike instanceof Enum_) {
                continue;
            }

            $privateConstants = $this->privateConstants($classLike);
            if ($privateConstants === []) {
                continue;
            }

            $usage = $this->constantUsage($classLike, $this->ownClassName($classLike));
            // A dynamic fetch such as `self::{$name}` could read any constant, so the class reports nothing.
            if ($usage['hasDynamicReference']) {
                continue;
            }

            // Reads in used traits count too; a used trait that is missing, duplicated or holds a dynamic fetch leaves the class unreported.
            $traitReads = $this->traitReads($this->usedTraits($classLike), $traits, $this->ownClassName($classLike));
            if ($traitReads !== null) {
                array_push($findings, ...$this->findingsForUnusedConstants(
                    $analysisUnit, $definition, $classLike, $privateConstants, $usage['referencedNames'] + $traitReads,
                ));
            }
        }

        return $findings;
    }

    /**
     * Collects the constant names read inside the used traits, following traits that use further traits.
     *
     * @param list<string> $pending - Lowercase qualified names of the traits the class uses directly.
     * @param array<string, Trait_|null> $traits - Traits declared in the file; null marks a name declared twice.
     *
     * @param string|null $ownerName - Class whose private constants are visible from the trait.
     * @return array<string, true>|null - Empty for no own-class reads. Null when a trait cannot be resolved or a constant name is computed.
     */
    private function traitReads(array $pending, array $traits, ?string $ownerName): ?array
    {
        $visited = [];
        $reads = [];
        while ($pending !== []) {
            $name = array_pop($pending);
            // Read each trait once, which also stops a cycle of traits using each other from looping forever.
            if (isset($visited[$name])) {
                continue;
            }
            $visited[$name] = true;
            $trait = $traits[$name] ?? null;
            // A trait declared in another file, or twice in this one, cannot be read here, so the class stays unreported.
            if ($trait === null) {
                return null;
            }

            $usage = $this->constantUsage($trait, $ownerName);
            // A computed constant name can reach any private constant, so no unused finding is reliable for this class.
            if ($usage['hasDynamicReference']) {
                return null;
            }
            $reads += $usage['referencedNames'];
            array_push($pending, ...$this->usedTraits($trait));
        }

        return $reads;
    }

    /**
     * Lists the traits a class, trait or enum pulls in with `use`, as resolved names for lookup in this file's trait index.
     *
     * @param Class_|Trait_|Enum_ $classLike - Owner of the trait uses.
     *
     * @return list<string> - Lowercase qualified trait names.
     */
    private function usedTraits(Class_|Trait_|Enum_ $classLike): array
    {
        $traits = [];
        foreach ($classLike->getTraitUses() as $use) {
            foreach ($use->traits as $name) {
                $resolved = $name->getAttribute('resolvedName', $name);
                $traits[] = strtolower($resolved instanceof Node\Name ? $resolved->toString() : $name->toString());
            }
        }

        return $traits;
    }

    /**
     * Collects the private constants declared directly on one class-like, keyed by name.
     *
     * @param Class_|Trait_|Enum_ $classLike - Class-like declaration whose private constants are collected.
     *
     * @return array<string, Node\Const_> - candidate private declarations keyed by constant name; empty when the class-like declares none.
     */
    private function privateConstants(Class_|Trait_|Enum_ $classLike): array
    {
        $privateConstants = [];


        foreach ($classLike->stmts as $stmt) {

            if (!$stmt instanceof Stmt\ClassConst || !$stmt->isPrivate()) {
                continue;
            }


            foreach ($stmt->consts as $constant) {
                $privateConstants[$constant->name->toString()] = $constant;
            }
        }

        return $privateConstants;
    }

    /**
     * Collects literal own-class constant names read in scope and whether a dynamic fetch blocks precise findings.
     *
     * @param Class_|Trait_|Enum_ $classLike - Declaration whose constant fetches are checked.
     * @param string|null $ownClassName - Name for explicit own-class fetches, or null when summarizing an imported trait.
     *
     * @return array{referencedNames: array<string, true>, hasDynamicReference: bool} - Own-class names; true when a dynamic name blocks findings.
     */
    private function constantUsage(Class_|Trait_|Enum_ $classLike, ?string $ownClassName): array
    {
        $referencedNames      = [];
        $hasDynamicReference  = false;
        $allNodes             = (new NodeFinder())->findInstanceOf($classLike->stmts, Expr\ClassConstFetch::class);


        foreach ($allNodes as $node) {
            // Only a fetch targeting this same class counts as an in-scope read.
            if (!$this->refersToOwnClass($node->class, $ownClassName)) {
                continue;
            }

            $name = $this->constantName($node);

            // A dynamic name we cannot read leaves every private constant ambiguous.
            if ($name === null) {
                $hasDynamicReference = true;
                continue;
            }

            $referencedNames[$name] = true;
        }

        return ['referencedNames' => $referencedNames, 'hasDynamicReference' => $hasDynamicReference];
    }

    /**
     * Reads the literal constant name from a fetch, or null for a dynamic name.
     *
     * @param Expr\ClassConstFetch $node - Candidate fetch already known to target the current class-like.
     *
     * @return string|null - Literal name including class, or null when computed at runtime.
     */
    private function constantName(Expr\ClassConstFetch $node): ?string
    {

        if (!$node->name instanceof Node\Identifier) {
            return null;
        }

        return $node->name->toString();
    }

    /**
     * Builds one finding per declared private constant whose name never appears among the reads.
     *
     * @param AnalysisUnit                $analysisUnit - Supplies the display path stamped on each finding.
     * @param RuleDefinition              $definition - Supplies the rule id, severity, pillar, and tier copied into every finding.
     * @param Class_|Trait_|Enum_         $classLike - Owner whose name prefixes each reported symbol.
     * @param array<string, Node\Const_>  $privateConstants - Private constants declared directly on the class-like.
     * @param array<string, true>         $referencedNames - Literal private-constant names read in scope.
     *
     * @return list<Finding> - Findings for unread private constants.
     */
    private function findingsForUnusedConstants(
        AnalysisUnit        $analysisUnit,
        RuleDefinition      $definition,
        Class_|Trait_|Enum_ $classLike,
        array               $privateConstants,
        array               $referencedNames,
    ): array {
        $findings  = [];
        $className = $this->resolveClassName($classLike);


        foreach ($privateConstants as $name => $constant) {

            if (isset($referencedNames[$name])) {
                continue;
            }

            $symbol     = sprintf('%s::%s', $className, $name);
            $findings[] = new Finding(
                ruleId:      $definition->id,
                message:     sprintf('Private constant %s is never read.', $symbol),
                filePath:    $analysisUnit->file->displayPath,
                line:        $constant->getStartLine(),
                severity:    $definition->defaultSeverity,
                pillar:      $definition->pillar,
                tier:        $definition->tier,
                confidence:  $definition->confidence,
                endLine:     $constant->getEndLine() > 0 ? $constant->getEndLine() : null,
                symbol:      $symbol,
                remediation: 'Remove the unused private constant.',
            );
        }

        return $findings;
    }

    /**
     * Returns the class-like's declared short name, or null for an anonymous class.
     *
     * @param Class_|Trait_|Enum_ $node - Class-like declaration whose short name is used for self-reference checks.
     *
     * @return string|null - declared short name, or null for anonymous classes and malformed input.
     */
    private function ownClassName(Class_|Trait_|Enum_ $node): ?string
    {
        return ($node->namespacedName ?? $node->name)?->toString();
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
            // Anonymous classes have no name node, so fall back to a stable placeholder for the symbol string.
            return $node->name?->toString() ?? 'class@anonymous';
        }

        // Traits and enums are always named; the line-tagged fallback only guards against malformed input.
        return $node->name?->toString() ?? sprintf('unknown@%d', $node->getStartLine());
    }

    /**
     * Reports whether a constant-fetch target points back at the enclosing class-like scope.
     *
     * @param Node        $class - Class reference from a constant fetch.
     * @param string|null $ownClassName - Enclosing class-like name to compare against, or null when there is none.
     *
     * @return bool - true for self::/static::/$this:: or the enclosing class name; false for dynamic and foreign targets.
     */
    private function refersToOwnClass(Node $class, ?string $ownClassName): bool
    {

        if ($class instanceof Expr\Variable) {
            return $class->name === 'this';
        }


        if (!$class instanceof Node\Name) {
            return false;
        }

        $reference = strtolower($class->toString());


        if ($reference === 'self' || $reference === 'static') {
            return true;
        }

        // Otherwise it matches only when the referenced name equals this class's own name.
        $resolved = $class->getAttribute('resolvedName', $class);
        return $ownClassName !== null && $resolved instanceof Node\Name && $resolved->toLowerString() === strtolower($ownClassName);
    }
}

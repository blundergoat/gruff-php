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

/**
 * Reports a private class constant that nothing in its own class, trait or enum reads, so the user can delete dead declarations.
 *
 * Runs once per analysed file. A read counts when it sits in the declaring body or in a trait that body uses, declared in the same file.
 * Used traits are followed through their own trait uses.
 * A trait's constant also counts as read when a same-file class that uses the trait reads it.
 * A literal lookup such as `constant('self::MAX')` counts as a read, and so does a fetch through a variable such as `$other::MAX`,
 * because the variable may hold this class. A nested class is its own scope: its reads never count for the class around it.
 *
 * A computed name, as in `self::{$name}` or `constant($name)`, or a used trait that is missing from the file or declared twice,
 * leaves the class unreported. A trait declared twice may pull in any other trait, so the file's traits go unreported with it.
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

        $classLikes = [];
        // Keep the declarations that can own private constants or use traits.
        foreach (NodeIndex::nodesOfAny($analysisUnit, [Class_::class, Trait_::class, Enum_::class]) as $node) {
            if ($node instanceof Class_ || $node instanceof Trait_ || $node instanceof Enum_) {
                $classLikes[] = $node;
            }
        }

        $definition = $this->definition();
        $findings = [];
        $knownReads = [];
        foreach ($classLikes as $classLike) {
            $privateConstants = $this->privateConstants($classLike);
            if ($privateConstants === []) {
                continue;
            }

            $reads = $this->scopeReads($classLike, $traits, $knownReads);
            // PHP copies a trait's private constants into each class that uses it, so reads in those classes count too.
            if ($reads !== null && $classLike instanceof Trait_) {
                $consumerReads = $this->consumerReads($classLike, $classLikes, $traits, $knownReads);
                $reads = $consumerReads === null ? null : $reads + $consumerReads;
            }

            // Null means a computed name or an unresolved trait could reach any constant, so the declaration reports nothing.
            if ($reads !== null) {
                array_push($findings, ...$this->findingsForUnusedConstants($analysisUnit, $definition, $classLike, $privateConstants, $reads));
            }
        }

        return $findings;
    }

    /**
     * Collects the constant names read in a declaration's own body and in the same-file traits it uses.
     *
     * @param Class_|Trait_|Enum_ $classLike - Declaration whose scope is read.
     * @param array<string, Trait_|null> $traits - Traits declared in the file; null marks a name declared twice.
     * @param array<int, array<string, true>|null> $knownReads - Results already worked out in this file, by declaration; filled in here.
     *
     * @return array<string, true>|null - Names read in scope. Null when a computed name or an unresolved trait makes the reads unreliable.
     */
    private function scopeReads(Class_|Trait_|Enum_ $classLike, array $traits, array &$knownReads): ?array
    {
        $declaration = spl_object_id($classLike);
        // Every trait in the file asks for the reads of each declaration that uses it, so work them out once.
        if (array_key_exists($declaration, $knownReads)) {
            return $knownReads[$declaration];
        }

        $ownClassName = $this->ownClassName($classLike);
        $usage = $this->constantUsage($classLike, $ownClassName);
        // Reads in used traits count too; a used trait that is missing, duplicated or holds a computed name leaves the class unreported.
        $traitReads = $usage['hasDynamicReference'] ? null : $this->traitReads($this->usedTraits($classLike), $traits, $ownClassName);

        return $knownReads[$declaration] = $traitReads === null ? null : $usage['referencedNames'] + $traitReads;
    }

    /**
     * Collects the constant names read by the same-file classes, traits and enums that use a trait.
     *
     * @param Trait_ $trait - Trait whose private constants are being checked.
     * @param list<Class_|Trait_|Enum_> $classLikes - Every class, trait and enum declared in the file.
     * @param array<string, Trait_|null> $traits - Traits declared in the file; null marks a name declared twice.
     * @param array<int, array<string, true>|null> $knownReads - Results already worked out in this file, by declaration; filled in here.
     *
     * @return array<string, true>|null - Names read by users of the trait; empty when the file has none. Null when a user's reads are unreliable.
     */
    private function consumerReads(Trait_ $trait, array $classLikes, array $traits, array &$knownReads): ?array
    {
        $traitName = strtolower((string) $this->ownClassName($trait));
        $reads = [];
        foreach ($classLikes as $classLike) {
            $usesTrait = $classLike === $trait ? false : $this->usesTrait($classLike, $traitName, $traits);
            // The trait's own reads are already counted, and another declaration matters only when it uses the trait.
            if ($usesTrait === false) {
                continue;
            }

            $scopeReads = $usesTrait === null ? null : $this->scopeReads($classLike, $traits, $knownReads);
            // A user with a computed name or an unresolved trait, or a possible user, could read any of the trait's constants.
            if ($scopeReads === null) {
                return null;
            }

            $reads += $scopeReads;
        }

        return $reads;
    }

    /**
     * Reports whether a declaration uses a trait directly or through other same-file traits.
     *
     * @param Class_|Trait_|Enum_ $classLike - Declaration whose trait uses are followed.
     * @param string $traitName - Lowercase qualified name of the trait to look for.
     * @param array<string, Trait_|null> $traits - Traits declared in the file; null marks a name declared twice.
     *
     * @return bool|null - True when the trait is among the declaration's trait uses or theirs. Null when a trait declared twice hides the answer.
     */
    private function usesTrait(Class_|Trait_|Enum_ $classLike, string $traitName, array $traits): ?bool
    {
        $pending = $this->usedTraits($classLike);
        $visited = [];
        $isHidden = false;
        while ($pending !== []) {
            $name = array_pop($pending);
            if ($name === $traitName) {
                return true;
            }
            // Follow each trait once, which also stops a cycle of traits using each other from looping forever.
            if (isset($visited[$name])) {
                continue;
            }

            $visited[$name] = true;
            $used = $traits[$name] ?? null;
            // A trait declared twice could use the trait through either declaration, so the walk cannot rule it out.
            $isHidden = $isHidden || ($used === null && array_key_exists($name, $traits));
            // A trait declared in another file cannot be followed further.
            if ($used !== null) {
                array_push($pending, ...$this->usedTraits($used));
            }
        }

        return $isHidden ? null : false;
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
     * Collects own-class constant names read in scope, by fetch or `constant()` lookup, and whether a dynamic name blocks precise findings.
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
        $calls                = [];
        foreach ($this->ownScopeLookups($classLike->stmts) as $node) {
            // Function calls are read together below, once the fetches are known.
            if ($node instanceof Expr\FuncCall) {
                $calls[] = $node;
                continue;
            }
            // Only a fetch that can target this same class counts as an in-scope read.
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

        $callReads = $this->constantCallReads($calls, $ownClassName);

        return [
            'referencedNames' => $referencedNames + ($callReads ?? []),
            'hasDynamicReference' => $hasDynamicReference || $callReads === null,
        ];
    }

    /**
     * Collects the constant fetches and function calls that run in a declaration's own scope.
     * A nested class has its own `self`, and PHP does not let it read the private constants of the class around it, so its body is skipped.
     *
     * @param array<mixed> $nodes - Sibling nodes or scalar fields from the parser.
     *
     * @return list<Expr\ClassConstFetch|Expr\FuncCall> - Lookups in source order, including those in closures and arrow functions.
     */
    private function ownScopeLookups(array $nodes): array
    {
        $lookups = [];
        foreach ($nodes as $node) {
            // A field can hold a list, such as a method's statements or a call's arguments.
            if (is_array($node)) {
                array_push($lookups, ...$this->ownScopeLookups($node));
                continue;
            }
            // Scalar fields hold no code, and a nested class is analysed as its own declaration.
            if (!$node instanceof Node || $node instanceof Stmt\ClassLike) {
                continue;
            }
            // A lookup can sit inside another, such as a fetch passed as a call's argument, so keep descending after recording it.
            if ($node instanceof Expr\ClassConstFetch || $node instanceof Expr\FuncCall) {
                $lookups[] = $node;
            }

            foreach ($node->getSubNodeNames() as $field) {
                array_push($lookups, ...$this->ownScopeLookups([$node->{$field}]));
            }
        }

        return $lookups;
    }

    /**
     * Collects own-class constant names read through PHP's `constant()` function, which can read private constants inside their class.
     *
     * @param list<Expr\FuncCall> $calls - Function calls made in the declaration's own scope.
     * @param string|null $ownClassName - Name for explicit own-class lookups, or null for an anonymous class.
     *
     * @return array<string, true>|null - Names read by literal lookups such as `constant('self::MAX')`. Null when a lookup name is computed.
     */
    private function constantCallReads(array $calls, ?string $ownClassName): ?array
    {
        $reads = [];
        foreach ($calls as $call) {
            // An import can rename the function or put another one under its name, so prefer the name the parser resolved.
            $function = $call->name instanceof Node\Name ? $call->name->getAttribute('resolvedName', $call->name) : null;
            // No other function reads a constant by name.
            if (!$function instanceof Node\Name || $function->toLowerString() !== 'constant') {
                continue;
            }

            $lookup = $call->isFirstClassCallable() ? null : ($call->getArgs()[0]->value ?? null);
            // A computed name such as `self::class . '::' . $name` could read any private constant.
            if (!$lookup instanceof Node\Scalar\String_) {
                return null;
            }

            $parts = explode('::', $lookup->value, 2);
            $class = strtolower(ltrim($parts[0], '\\'));
            $isOwnClass = $class === 'self' || $class === 'static' || ($ownClassName !== null && $class === strtolower($ownClassName));
            // A literal without `::` names a global constant, and another class's constant is not a read here.
            if (isset($parts[1]) && $isOwnClass) {
                $reads[$parts[1]] = true;
            }
        }

        return $reads;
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
     * Reports whether a constant-fetch target can point back at the enclosing class-like scope.
     *
     * @param Node        $class - Class reference from a constant fetch.
     * @param string|null $ownClassName - Enclosing class-like name to compare against, or null when there is none.
     *
     * @return bool - true for self::/static::, the enclosing class name, or a variable or other expression; false for another named class.
     */
    private function refersToOwnClass(Node $class, ?string $ownClassName): bool
    {
        // `$this`, another object of this class, or a variable holding its name can each reach a private constant here.
        if (!$class instanceof Node\Name) {
            return true;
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

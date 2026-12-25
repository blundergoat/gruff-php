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
 * Reports private constants with no known reads in a class, trait or enum.
 * Within a file, the rule follows nested trait imports. A computed constant name or unresolved import can hide a read, so it skips that declaration.
 *
 * A consumer in another scanned file can clear a trait warning with a read such as `self::LIMIT` or `$this::LIMIT`.
 * A read like `$other::LIMIT` can prevent a local warning, but the variable alone cannot establish a cross-file reference.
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
     * Checks local reads and records references to imported constants for the scan.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file containing the declarations and reads.
     * @param RuleContext  $ruleContext  - Shares trait uses when the scan covers multiple files.
     *
     * @return list<Finding> - One finding per unread constant in a resolved scope. Trait findings stay provisional with a shared collector.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $traits     = $this->fileTraits($analysisUnit);
        $classLikes = [];
        // Keep the declarations that can own private constants or use traits.
        foreach (NodeIndex::nodesOfAny($analysisUnit, [Class_::class, Trait_::class, Enum_::class]) as $node) {
            if ($node instanceof Class_ || $node instanceof Trait_ || $node instanceof Enum_) {
                $classLikes[] = $node;
            }
        }

        $definition = $this->definition();
        $findings   = [];
        $knownReads = [];
        $traitUsage = $ruleContext->traitUsage ?? new TraitMemberUsage();
        foreach ($classLikes as $classLike) {
            // A class can read an imported constant even when it declares no private constants of its own.
            if ($classLike->getTraitUses() !== []) {
                $usage = $this->constantUsage($classLike, $this->ownClassName($classLike), requireKnownOwner: true);
                $traitUsage->references($classLike, $usage['referencedNames'], methods: false);
            }
            $privateConstants = $this->privateConstants($classLike);
            if ($privateConstants === []) {
                continue;
            }

            $reads = $this->scopeReads($classLike, $traits, $knownReads);
            // PHP copies a trait's private constants into each class that uses it, so reads in those classes count too.
            if ($reads !== null && $classLike instanceof Trait_) {
                $consumerReads = $this->consumerReads($classLike, $classLikes, $traits, $knownReads);
                $reads         = $consumerReads === null ? null : $reads + $consumerReads;
            }

            // An empty set means no reads. Null means a computed name or unresolved trait makes deletion advice unreliable.
            if ($reads !== null) {
                array_push($findings, ...$this->findingsForUnusedConstants($analysisUnit, $definition, $classLike, $privateConstants, $reads, $traitUsage));
            }
        }

        return $ruleContext->traitUsage === null ? TraitMemberUsage::resolve($findings, $traitUsage->facts()) : $findings;
    }

    /**
     * @param AnalysisUnit $analysisUnit - File containing the declarations under inspection.
     * @return array<string, Trait_|null> - Qualified names mapped to local traits. Null marks a duplicate that cannot resolve a read.
     */
    private function fileTraits(AnalysisUnit $analysisUnit): array
    {
        $traits = [];
        foreach (NodeIndex::nodesOf($analysisUnit, Trait_::class) as $trait) {
            $name = $trait->namespacedName ?? $trait->name;
            if ($name !== null) {
                $key          = $name->toLowerString();
                $traits[$key] = array_key_exists($key, $traits) ? null : $trait;
            }
        }

        return $traits;
    }

    /**
     * Collects the constant names read in a declaration's own body and in the same-file traits it uses.
     *
     * @param Class_|Trait_|Enum_                  $classLike  - Declaration whose scope is read.
     * @param array<string, Trait_|null>           $traits     - Traits declared in the file; null marks a name declared twice.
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
        $usage        = $this->constantUsage($classLike, $ownClassName);
        // A computed name in the declaration already rules out a warning, so there is no need to inspect its traits.
        $traitReads = $usage['hasDynamicReference'] ? null : $this->traitReads($this->usedTraits($classLike), $traits, $ownClassName);

        return $knownReads[$declaration] = $traitReads === null ? null : $usage['referencedNames'] + $traitReads;
    }

    /**
     * Collects the constant names read by the same-file classes, traits and enums that use a trait.
     *
     * @param Trait_                               $trait      - Trait whose private constants are being checked.
     * @param list<Class_|Trait_|Enum_>            $classLikes - Every class, trait and enum declared in the file.
     * @param array<string, Trait_|null>           $traits     - Traits declared in the file; null marks a name declared twice.
     * @param array<int, array<string, true>|null> $knownReads - Results already worked out in this file, by declaration; filled in here.
     *
     * @return array<string, true>|null - Names read by users of the trait; empty when the file has none. Null when a user's reads are unreliable.
     */
    private function consumerReads(Trait_ $trait, array $classLikes, array $traits, array &$knownReads): ?array
    {
        $traitName = strtolower((string) $this->ownClassName($trait));
        $reads     = [];
        foreach ($classLikes as $classLike) {
            $usesTrait = $classLike === $trait ? false : $this->usesTrait($classLike, $traitName, $traits);
            // The trait's own reads are already counted, and another declaration matters only when it uses the trait.
            if ($usesTrait === false) {
                continue;
            }

            $scopeReads = $usesTrait === null ? null : $this->scopeReads($classLike, $traits, $knownReads);
            // If we cannot determine whether or how this declaration uses the trait, any of its constants could be read.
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
     * @param Class_|Trait_|Enum_        $classLike - Declaration whose trait uses are followed.
     * @param string                     $traitName - Lowercase qualified name of the trait to look for.
     * @param array<string, Trait_|null> $traits    - Traits declared in the file; null marks a name declared twice.
     *
     * @return bool|null - True when the trait is among the declaration's trait uses or theirs. Null when a trait declared twice hides the answer.
     */
    private function usesTrait(Class_|Trait_|Enum_ $classLike, string $traitName, array $traits): ?bool
    {
        $pending  = $this->usedTraits($classLike);
        $visited  = [];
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
            $used           = $traits[$name] ?? null;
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
     * @param list<string>               $pending   - Lowercase qualified names of the traits the class uses directly.
     * @param array<string, Trait_|null> $traits    - Traits declared in the file. Null marks a name declared twice.
     * @param string|null                $ownerName - Class whose constants the trait can read, or null for an anonymous class.
     *
     * @return array<string, true>|null - Empty for no own-class reads. Null when a trait cannot be resolved or a constant name is computed.
     */
    private function traitReads(array $pending, array $traits, ?string $ownerName): ?array
    {
        $visited = [];
        $reads   = [];
        while ($pending !== []) {
            $name = array_pop($pending);
            // Read each trait once, which also stops a cycle of traits using each other from looping forever.
            if (isset($visited[$name])) {
                continue;
            }
            $visited[$name] = true;
            $trait          = $traits[$name] ?? null;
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
     * A template loaded with `include` or `require` runs in the same scope, so it can read any of them too.
     *
     * @param Class_|Trait_|Enum_ $classLike         - Declaration whose constant fetches are checked.
     * @param string|null         $ownClassName      - Name for explicit own-class fetches, or null for an anonymous class.
     * @param bool                $requireKnownOwner - For cross-file matches, accept named owners and `$this` but skip other variables.
     *
     * @return array{referencedNames: array<string, true>, hasDynamicReference: bool} - Own-class names; true when a dynamic name blocks findings.
     */
    private function constantUsage(Class_|Trait_|Enum_ $classLike, ?string $ownClassName, bool $requireKnownOwner = false): array
    {
        $referencedNames     = [];
        $hasDynamicReference = false;
        foreach ($this->ownScopeLookups($classLike->stmts) as $node) {
            // The `_once` forms load classes and functions, not templates.
            if ($node instanceof Expr\Include_) {
                $hasDynamicReference = $hasDynamicReference || in_array($node->type, [Expr\Include_::TYPE_INCLUDE, Expr\Include_::TYPE_REQUIRE], true);
                continue;
            }
            if ($node instanceof Expr\FuncCall) {
                // A computed lookup blocks local warnings, but other calls can still prove a read in an imported trait.
                if (!$this->recordConstantCall($node, $ownClassName, $referencedNames)) {
                    $hasDynamicReference = true;
                }
                continue;
            }
            // Only a fetch that can target this same class counts as an in-scope read.
            $isThis = $node->class instanceof Expr\Variable && $node->class->name === 'this';
            if (($requireKnownOwner && !$isThis && !$node->class instanceof Node\Name) || !$this->refersToOwnClass($node->class, $ownClassName)) {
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
     * Collects the constant fetches, function calls and file includes that run in a declaration's own scope.
     * A nested class has its own `self`, and PHP does not let it read the private constants of the class around it, so its body is skipped.
     *
     * @param array<mixed> $nodes - Sibling nodes or scalar fields from the parser.
     *
     * @return list<Expr\ClassConstFetch|Expr\FuncCall|Expr\Include_> - Lookups in source order, including those in closures and arrow functions.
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
            if ($node instanceof Expr\ClassConstFetch || $node instanceof Expr\FuncCall || $node instanceof Expr\Include_) {
                $lookups[] = $node;
            }

            foreach ($node->getSubNodeNames() as $field) {
                array_push($lookups, ...$this->ownScopeLookups([$node->{$field}]));
            }
        }

        return $lookups;
    }

    /**
     * Records a literal lookup such as `constant('self::MAX')` without losing reads on either side of a computed lookup.
     *
     * @param Expr\FuncCall       $call            - Function call in the declaration's own scope.
     * @param string|null         $ownClassName    - Name for explicit own-class lookups, or null for an anonymous class.
     * @param array<string, true> $referencedNames - Names read by the current declaration.
     *
     * @return bool - False only when a call to `constant()` could read an unknown name.
     */
    private function recordConstantCall(Expr\FuncCall $call, ?string $ownClassName, array &$referencedNames): bool
    {
        // An import can rename the function or put another one under its name, so prefer the name the parser resolved.
        $function = $call->name instanceof Node\Name ? $call->name->getAttribute('resolvedName', $call->name) : null;
        if (!$function instanceof Node\Name || $function->toLowerString() !== 'constant') {
            return true;
        }

        $lookup = $call->isFirstClassCallable() ? null : ($call->getArgs()[0]->value ?? null);
        if (!$lookup instanceof Node\Scalar\String_) {
            return false;
        }

        $parts      = explode('::', $lookup->value, 2);
        $class      = strtolower(ltrim($parts[0], '\\'));
        $isOwnClass = $class === 'self' || $class === 'static' || ($ownClassName !== null && $class === strtolower($ownClassName));
        // Only a qualified lookup on this class can read one of its private constants.
        if (isset($parts[1]) && $isOwnClass) {
            $referencedNames[$parts[1]] = true;
        }

        return true;
    }

    /**
     * Reads the literal constant name from a fetch, or null for a dynamic name.
     *
     * @param Expr\ClassConstFetch $node - Candidate fetch already known to target the current class-like.
     *
     * @return string|null - Identifier after `::`, including the keyword `class`, or null for a computed name.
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
     * @param AnalysisUnit               $analysisUnit     - Supplies the display path stamped on each finding.
     * @param RuleDefinition             $definition       - Supplies the rule id, severity, pillar, and tier copied into every finding.
     * @param Class_|Trait_|Enum_        $classLike        - Owner whose name prefixes each reported symbol.
     * @param array<string, Node\Const_> $privateConstants - Private constants declared directly on the class-like.
     * @param array<string, true>        $referencedNames  - Literal private-constant names read in scope.
     * @param TraitMemberUsage           $traitUsage       - Pending trait findings for the scanned files.
     *
     * @return list<Finding> - Findings for unread private constants.
     */
    private function findingsForUnusedConstants(
        AnalysisUnit        $analysisUnit,
        RuleDefinition      $definition,
        Class_|Trait_|Enum_ $classLike,
        array               $privateConstants,
        array               $referencedNames,
        TraitMemberUsage    $traitUsage,
    ): array {
        $findings  = [];
        $className = $this->resolveClassName($classLike);


        foreach ($privateConstants as $name => $constant) {

            if (isset($referencedNames[$name])) {
                continue;
            }

            $symbol  = sprintf('%s::%s', $className, $name);
            $finding = new Finding(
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
            $findings[] = $finding;
            if ($classLike instanceof Trait_) {
                $traitUsage->candidate($classLike, $name, $finding);
            }
        }

        return $findings;
    }

    /**
     * Uses the resolved name so a consumer in another namespace can identify the same declaration.
     *
     * @param Class_|Trait_|Enum_ $node - Class-like declaration to check for self-references.
     *
     * @return string|null - Qualified name when resolved, short name otherwise, or null for an unnamed declaration.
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
     * @param Node        $class        - Class reference from a constant fetch.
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

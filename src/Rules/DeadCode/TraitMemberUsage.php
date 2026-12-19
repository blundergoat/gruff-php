<?php

declare(strict_types=1);

namespace GruffPhp\Rules\DeadCode;

use GruffPhp\Results\Finding\Finding;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Trait_;

/**
 * Matches apparently unused private trait members with reads and calls in the scanned files.
 * A class can use a member declared in another file, so a warning from the trait file alone is provisional.
 *
 * Workers send qualified trait names, member names and optional finding fingerprints alongside their results.
 * The parent can then match references to warnings without retaining syntax trees.
 *
 * @phpstan-type MemberFact array{trait: string, member: string, finding: string|null}
 */
final class TraitMemberUsage
{
    /** @var list<MemberFact> - A null fingerprint denotes a consumer reference. */
    private array $facts = [];

    /**
     * Records which warning a matching consumer can clear later.
     *
     * @param Trait_  $trait   - Declaration containing the apparently unused member.
     * @param string  $member  - Case-sensitive constant or lowercase method name with parentheses.
     * @param Finding $finding - Candidate to withdraw if a scanned consumer uses the member.
     * @return void - Stores the fingerprint only for a qualified trait name. A short name could match another namespace.
     */
    public function candidate(Trait_ $trait, string $member, Finding $finding): void
    {
        if (isset($trait->namespacedName)) {
            $name          = $trait->namespacedName->toLowerString();
            $this->facts[] = ['trait' => $name, 'member' => $member, 'finding' => $finding->fingerprint()];
        }
    }

    /**
     * Associates each read or call with the traits the consumer imports directly.
     *
     * @param ClassLike           $consumer - Class, enum or trait that imports other traits.
     * @param array<array-key, true> $names    - Literal reads or calls resolved against the consumer.
     * @param bool                $methods  - Method names ignore case and occupy a separate namespace from constants.
     * @return void - Skips overridden methods and imports with method adaptations when matching calls.
     */
    public function references(ClassLike $consumer, array $names, bool $methods): void
    {
        foreach ($consumer->getTraitUses() as $use) {
            // An adaptation can rename a method or select a different trait's implementation.
            if ($methods && $use->adaptations !== []) {
                continue;
            }
            foreach ($use->traits as $trait) {
                $resolved = $trait->getAttribute('resolvedName', $trait);
                if ($resolved instanceof Name) {
                    $this->recordReferences($resolved->toLowerString(), $consumer, $names, $methods);
                }
            }
        }
    }

    /**
     * Records references that can clear a warning on the imported trait.
     * Calls to a method declared by the consumer resolve to that method even when the trait has the same name.
     *
     * @param string              $trait    - Qualified name resolved at the use statement.
     * @param ClassLike           $consumer - Declaration whose own methods take precedence over imported methods.
     * @param array<array-key, true> $names    - Names reached by the consumer.
     * @param bool                $methods  - True for calls, false for constant reads.
     * @return void - Stores one reference per member, excluding calls to an override.
     */
    private function recordReferences(string $trait, ClassLike $consumer, array $names, bool $methods): void
    {
        foreach ($names as $name => $_) {
            // PHP can turn a lookup such as "123" into an integer key. It cannot match a declared member.
            if (is_int($name) || ($methods && $consumer->getMethod($name) !== null)) {
                continue;
            }
            $this->facts[] = ['trait' => $trait, 'member' => $methods ? $name . '()' : $name, 'finding' => null];
        }
    }

    /**
     * Supplies the records needed to resolve warnings after the file scan.
     *
     * @return list<MemberFact> - Empty when the collector saw neither a candidate nor a consumer reference.
     */
    public function facts(): array
    {
        return $this->facts;
    }

    /**
     * Resolve after joining all scanned files so file order and worker count cannot affect deletion advice.
     *
     * @param list<Finding>    $findings - Per-file results including candidate trait findings.
     * @param list<MemberFact> $facts    - Declarations and references from this scan alone.
     * @return list<Finding> - Unrelated findings and candidates with no unambiguous consumer reference.
     */
    public static function resolve(array $findings, array $facts): array
    {
        $candidates = [];
        $used       = [];
        foreach ($facts as $fact) {
            $key = $fact['trait'] . '::' . $fact['member'];
            if ($fact['finding'] === null) {
                $used[$key] = true;
            } else {
                $candidates[$key][] = $fact['finding'];
            }
        }

        $fingerprintsToRemove = [];
        foreach (array_intersect_key($candidates, $used) as $candidateFingerprints) {
            // A reference alone cannot identify the declaration when several candidates share the same qualified member name.
            if (count($candidateFingerprints) === 1) {
                $fingerprintsToRemove[$candidateFingerprints[0]] = true;
            }
        }
        if ($fingerprintsToRemove === []) {
            return $findings;
        }

        return array_values(array_filter($findings, static fn (Finding $finding): bool =>
            !in_array($finding->ruleId, [UnusedPrivateConstantRule::ID, UnusedPrivateMethodRule::ID], true)
            || !isset($fingerprintsToRemove[$finding->fingerprint()])));
    }
}

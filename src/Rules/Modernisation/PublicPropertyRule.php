<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Modernisation;

use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Rules\Shared\NodeIndex;
use GruffPhp\Rules\Shared\ParentDeclarations;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Flags public mutable instance properties as warnings, suggesting readonly declarations or invariant-preserving accessors.
 * Skips readonly classes, classes with Data, Dto, DTO, Payload, or ValueObject suffixes, and names matched case-insensitively against allowedClasses.
 * Covers declared and promoted properties with no readonly or restricted-set modifier; never rewrites source.
 * Skips properties that a parent class or interface already lets other code change, because PHP does not let the child close them.
 */
final readonly class PublicPropertyRule implements RuleInterface
{
    /**
     * Stable rule identifier for public property findings.
     */
    public const ID = 'modernisation.public-property';

    /**
     * Describes the public-property modernisation rule for the registry and reports.
     *
     * @return RuleDefinition - Rule metadata and defaults (warning severity, high confidence).
     */
    public function definition(): RuleDefinition
    {
        return new RuleDefinition(
            id:                 self::ID,
            name:               'Public mutable property',
            pillar:             Pillar::Modernisation,
            tier:               RuleTier::V01,
            defaultSeverity:    Severity::Warning,
            confidence:         Confidence::High,
            defaultOptions:     ['allowedClasses' => []],
            description:        'Flags public mutable state unless its fully qualified class is an explicit lifecycle or integration contract.',
            optionDescriptions: [
                'allowedClasses' => 'Fully qualified classes whose intentionally mutable public state is an explicit lifecycle or integration contract.',
            ],
            falsePositiveShapes: [
                [
                    'shape' => 'Internal lifecycle containers that expose read-mostly parsed state but deliberately clear it after analysis to release memory.',
                    'mitigation' => 'Add the exact fully qualified class to options.allowedClasses after verifying external mutation is part of the intended contract.',
                ],
            ],
        );
    }

    /**
     * Reports each public mutable declared or promoted property that exposes overwritable state.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file whose classes supply property declarations and finding locations.
     * @param RuleContext  $ruleContext  - Rule settings supplying the allowedClasses exemption, and the parent classes read so far.
     *
     * @return list<Finding> - One finding per non-exempt public mutable instance property; empty when none qualify.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $settings       = $ruleContext->settingsFor($this->definition());
        $allowedClasses = $this->normalizedClassSet($settings->stringListOption('allowedClasses'));
        $parents        = $ruleContext->parents ?? new ParentDeclarations($ruleContext->projectRoot);
        $findings       = [];


        foreach (NodeIndex::nodesOf($analysisUnit, Stmt\Class_::class) as $class) {
            $className = $this->resolvedClassName($class);

            // Readonly owners cannot expose writable properties; DTO suffixes and configured classes are intentional exemptions.
            if (
                $class->isReadonly()
                || ModernisationNodeHelper::isDtoClass($class)
                || ($className !== null && isset($allowedClasses[strtolower($className)]))
            ) {
                continue;
            }

            $exposed = [
                ...$this->declaredPropertyFindings($analysisUnit, $class),
                ...$this->promotedPropertyFindings($analysisUnit, $class),
            ];
            // Making an inherited public property readonly or private is a fatal error, so only the parent can act on it.
            $inherited = $exposed === [] ? [] : $parents->publicProperties($analysisUnit, $class);
            array_push($findings, ...array_values(array_diff_key($exposed, $inherited)));
        }

        return $findings;
    }

    /**
     * Normalizes configured class names into an exact case-insensitive lookup set.
     *
     * @param list<string> $classNames - Fully qualified class names supplied by rule config.
     *
     * @return array<string, true> - Lowercase class names without a leading namespace separator.
     */
    private function normalizedClassSet(array $classNames): array
    {
        $normalized = [];

        foreach ($classNames as $className) {
            $className = strtolower(ltrim(trim($className), '\\'));
            if ($className !== '') {
                $normalized[$className] = true;
            }
        }

        return $normalized;
    }

    /**
     * Returns the resolved class name, falling back to the declared short name.
     *
     * @param Stmt\Class_ $class - Class declaration whose name is used for the allowedClasses lookup.
     *
     * @return string|null - Resolved name without a leading separator, short name if unresolved, or null for anonymous classes.
     */
    private function resolvedClassName(Stmt\Class_ $class): ?string
    {
        $namespacedName = $class->namespacedName ?? null;
        if ($namespacedName instanceof Node\Name) {
            return ltrim($namespacedName->toString(), '\\');
        }

        return $class->name?->toString();
    }

    /**
     * Reports mutable public properties declared with property statements.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit providing the reported display path.
     * @param Stmt\Class_  $class        - Non-readonly, non-DTO class whose declarations are inspected.
     *
     * @return array<string, Finding> - One finding per public mutable declared property, by property name.
     */
    private function declaredPropertyFindings(AnalysisUnit $analysisUnit, Stmt\Class_ $class): array
    {
        $findings = [];


        foreach ($class->getProperties() as $property) {

            if (!$property->isPublic() || $property->isStatic() || !$this->hasOpenWriteSide($property)) {
                continue;
            }

            // One declaration can name several properties, so report each name separately.
            foreach ($property->props as $propertyProperty) {
                $name            = $propertyProperty->name->toString();
                $findings[$name] = $this->finding($analysisUnit, $propertyProperty, $name);
            }
        }

        return $findings;
    }

    /**
     * Reports whether a public declaration keeps its write side open to outside callers.
     *
     * @param Stmt\Property|Node\Param $declaration - Public property statement or parameter already confirmed as a public promotion.
     *
     * @return bool - True when no readonly or restricted-set modifier and no property hook closes the write side.
     */
    private function hasOpenWriteSide(Stmt\Property|Node\Param $declaration): bool
    {
        // PHP 8.4 asymmetric visibility keeps the read side public while closing the write side, so a
        // private(set) or protected(set) property leaves an outside caller nothing to overwrite.
        return !$declaration->isReadonly()
            && !$declaration->isPrivateSet()
            && !$declaration->isProtectedSet()
            && !$this->hooksGuardWrites($declaration);
    }

    /**
     * Reports whether PHP 8.4 property hooks leave no unchecked write.
     * A `set` hook runs on every write. A property computed by its `get` hook alone stores nothing to overwrite.
     *
     * @param Stmt\Property|Node\Param $declaration - Public declaration whose hooks are read.
     *
     * @return bool - False without hooks, or when a lone `get` hook reads a stored value that callers can still replace.
     */
    private function hooksGuardWrites(Stmt\Property|Node\Param $declaration): bool
    {
        foreach ($declaration->hooks as $hook) {
            if ($hook->name->toLowerString() === 'set') {
                return true;
            }
        }

        $name             = $declaration instanceof Stmt\Property ? $declaration->props[0]->name->toString() : null;
        $readsStoredValue = static fn (Node $node): bool => $node instanceof Node\Expr
            && ModernisationNodeHelper::isThisPropertyFetch($node, $name);

        return $declaration->hooks !== [] && (new NodeFinder())->findFirst($declaration->hooks, $readsStoredValue) === null;
    }

    /**
     * Reports mutable public properties promoted by a constructor.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit providing the reported display path.
     * @param Stmt\Class_  $class        - Non-readonly, non-DTO class whose constructor is inspected.
     *
     * @return array<string, Finding> - One finding per public mutable promoted property, by property name.
     */
    private function promotedPropertyFindings(AnalysisUnit $analysisUnit, Stmt\Class_ $class): array
    {
        // Constructor-promoted properties are parameter nodes, not property statements.
        $constructor = $class->getMethod('__construct');
        if ($constructor === null) {
            return [];
        }

        $findings = [];

        foreach ($constructor->params as $parameter) {

            if (!$parameter->isPromoted() || !$parameter->isPublic() || !$this->hasOpenWriteSide($parameter)) {
                continue;
            }

            if (!$parameter->var instanceof Node\Expr\Variable || !is_string($parameter->var->name)) {
                continue;
            }

            $findings[$parameter->var->name] = $this->finding($analysisUnit, $parameter, $parameter->var->name);
        }

        return $findings;
    }

    /**
     * Builds a public-property finding for one mutable declaration or promoted parameter.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit providing the reported display path.
     * @param Node         $node         - Property node whose start line anchors the finding.
     * @param string       $name         - Property name used by the message and metadata.
     *
     * @return Finding - Fixed-shape warning for one exposed mutable property.
     */
    private function finding(AnalysisUnit $analysisUnit, Node $node, string $name): Finding
    {
        return new Finding(
            ruleId:      self::ID,
            message:     sprintf('Public mutable property $%s exposes state directly.', $name),
            filePath:    $analysisUnit->file->displayPath,
            line:        $node->getStartLine(),
            severity:    Severity::Warning,
            pillar:      Pillar::Modernisation,
            tier:        RuleTier::V01,
            confidence:  Confidence::High,
            remediation: 'Prefer constructor-initialized readonly properties or methods that preserve invariants. If public mutation is an intentional lifecycle contract, add the fully qualified class to `rules.modernisation.public-property.options.allowedClasses`.',
            metadata:    [
                'property' => $name,
            ],
        );
    }
}

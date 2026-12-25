<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Docs;

use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;

/**
 * Flags a project whose root has no `README.md`, so the user gets a single reminder to add the entry-point
 * documentation every project needs.
 *
 * A project-level rule: it fires at most once per run (not once per file), keyed off the project root, and
 * caches the README presence check so repeated units stay cheap. Warning severity, high confidence.
 */
final class MissingReadmeRule implements RuleInterface
{
    /**
     * Stable identifier for the missing README rule.
     */
    public const ID = 'docs.missing-readme';

    /** @var array<string, bool> - Cached README presence checks keyed by project root. */
    private array $readmePresenceByRoot = [];

    /**
     * Tracks whether the project-level finding has already been emitted.
     */
    private bool $emitted = false;

    /**
     * Describes the missing-README rule for the registry and reports.
     *
     * @return RuleDefinition - Rule metadata and defaults (warning severity, high confidence).
     */
    public function definition(): RuleDefinition
    {
        return new RuleDefinition(
            id:              self::ID,
            name:            'Missing README',
            pillar:          Pillar::Documentation,
            tier:            RuleTier::V01,
            defaultSeverity: Severity::Warning,
            confidence:      Confidence::High,
        );
    }

    /**
     * Emits a single finding when the project root has no README file.
     *
     * @param AnalysisUnit $analysisUnit - Unused; README presence depends only on the project root.
     * @param RuleContext  $ruleContext - Supplies the project root that is checked once for a README file.
     *
     * @return list<Finding> - Missing README finding, or an empty list.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        if ($this->emitted) {
            // The project-level finding fires once per run; later units stay silent.
            return [];
        }

        $root          = $ruleContext->projectRoot;
        $readmePresent = $this->readmePresenceByRoot[$root]
            ??= self::readmeNames($root) !== [];


        if ($readmePresent) {
            return [];
        }

        $this->emitted = true;
        $definition    = $this->definition();

        return [
            new Finding(
                ruleId:      $definition->id,
                message:     'Project root has no README.md.',
                filePath:    'README.md',
                line:        null,
                severity:    $definition->defaultSeverity,
                pillar:      $definition->pillar,
                tier:        $definition->tier,
                confidence:  $definition->confidence,
                remediation: 'Add a README.md describing the project.',
            ),
        ];
    }

    /**
     * Lists the README files in a project root, in any letter case and with the usual text extensions.
     *
     * @param string $projectRoot - Directory to list.
     *
     * @return list<string> - Matching file names, such as `README.rst`; empty when there is none.
     */
    public static function readmeNames(string $projectRoot): array
    {
        $names = [];

        // An iterator still works on hosts that disable scandir().
        foreach (is_readable($projectRoot) ? new \DirectoryIterator($projectRoot) : [] as $entry) {
            // Match `README` alone or with a text extension, so `readme.rst` counts and `readme-old.php` or a folder does not.
            if ($entry->isFile() && preg_match('/^readme(?:\.(?:md|markdown|rst|adoc|txt|html?))?$/i', $entry->getFilename()) === 1) {
                $names[] = $entry->getFilename();
            }
        }
        sort($names);

        return $names;
    }
}

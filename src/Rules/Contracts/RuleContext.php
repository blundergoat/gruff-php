<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Contracts;

use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Config\RuleSettings;
use GruffPhp\Rules\DeadCode\TraitMemberUsage;
use GruffPhp\Rules\Shared\ParentDeclarations;

/**
 * Gives rules the project root for resolving paths and the configuration after applying user overrides.
 * File rules can also share a collector so a read or call in one file can clear an unused trait member warning in another.
 */
final readonly class RuleContext
{
    /**
     * Captures the project root and effective config for one analysis run.
     *
     * @param string                  $projectRoot - Project root for the analysis run.
     * @param AnalysisConfig          $config      - Effective analysis configuration.
     * @param TraitMemberUsage|null   $traitUsage  - Collects trait references for the caller. Null limits resolution to the current file.
     * @param ParentDeclarations|null $parents     - Parent classes read so far in this run. Null makes each rule read them again.
     */
    public function __construct(
        public string $projectRoot,
        public AnalysisConfig $config,
        public ?TraitMemberUsage $traitUsage = null,
        public ?ParentDeclarations $parents = null,
    ) {
    }

    /**
     * Looks up the effective settings for this rule.
     *
     * @param RuleDefinition $definition - Rule definition whose settings should be read.
     *
     * @return RuleSettings - Enabled flag, thresholds, and options for the rule.
     */
    public function settingsFor(RuleDefinition $definition): RuleSettings
    {

        return $this->config->ruleSettings($definition->id);
    }
}

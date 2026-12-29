<?php

declare(strict_types=1);

namespace GruffPhp\Rules;

use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Scoring\ScoreCalculator;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Rules\Contracts\ProjectRuleInterface;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use GruffPhp\Rules\Contracts\SourceTextRuleInterface;
use GruffPhp\Rules\Complexity\CognitiveComplexityRule;
use GruffPhp\Rules\Complexity\CyclomaticComplexityRule;
use GruffPhp\Rules\Complexity\HalsteadVolumeRule;
use GruffPhp\Rules\Complexity\MaintainabilityIndexRule;
use GruffPhp\Rules\Complexity\NestingDepthRule;
use GruffPhp\Rules\DeadCode\TraitMemberUsage;
use GruffPhp\Rules\DeadCode\UnusedPrivateConstantRule;
use GruffPhp\Rules\DeadCode\UnusedPrivateMethodRule;
use GruffPhp\Rules\Docs\MissingClassPhpdocRule;
use GruffPhp\Rules\Docs\MissingConstantPhpdocRule;
use GruffPhp\Rules\Docs\MissingFilePhpdocRule;
use GruffPhp\Rules\Docs\MissingParamTagRule;
use GruffPhp\Rules\Docs\MissingPropertyPhpdocRule;
use GruffPhp\Rules\Docs\MissingPhpdocRule;
use GruffPhp\Rules\Docs\MissingReadmeRule;
use GruffPhp\Rules\Docs\MissingReturnTagRule;
use GruffPhp\Rules\Docs\MissingThrowsTagRule;
use GruffPhp\Rules\Docs\ParamCommentRule;
use GruffPhp\Rules\Docs\RegexCommentRule;
use GruffPhp\Rules\Docs\ReturnCommentRule;
use GruffPhp\Rules\Docs\TodoDensityRule;
use GruffPhp\Rules\Docs\BarePhpdocTagsRule;
use GruffPhp\Rules\Docs\VarAnnotationDescriptionRule;
use GruffPhp\Rules\Modernisation\PublicPropertyRule;
use GruffPhp\Rules\Modernisation\ReadonlyPropertyCandidateRule;
use GruffPhp\Rules\Naming\AbbreviationAllowlistRule;
use GruffPhp\Rules\Naming\ClassFileMismatchRule;
use GruffPhp\Rules\Naming\ConfusingNameRule;
use GruffPhp\Rules\Naming\IdentifierQualityRule;
use GruffPhp\Rules\Naming\ShortVariableRule;
use GruffPhp\Rules\Naming\TestNamingConsistencyRule;
use GruffPhp\Rules\Security\DebugModeEnabledRule;
use GruffPhp\Rules\Security\DependencyComposerScriptRule;
use GruffPhp\Rules\Security\DisabledSslVerificationRule;
use GruffPhp\Rules\Security\ErrorSuppressionRule;
use GruffPhp\Rules\Security\ExtractCompactUserInputRule;
use GruffPhp\Rules\Security\HeaderInjectionRule;
use GruffPhp\Rules\Security\JwtVerifyBypassRule;
use GruffPhp\Rules\Security\PermissiveCorsRule;
use GruffPhp\Rules\Security\PlaintextTransportLiteralRule;
use GruffPhp\Rules\Security\RequestControlledUrlRule;
use GruffPhp\Rules\Security\SilentCatchRule;
use GruffPhp\Rules\Security\UnsafeArchiveExtractionRule;
use GruffPhp\Rules\Security\UnsafeXmlLoadingRule;
use GruffPhp\Rules\Shared\NodeIndex;
use GruffPhp\Rules\Shared\ParentDeclarations;
use GruffPhp\Rules\Size\SubstantiveLineCounter;
use GruffPhp\Rules\SensitiveData\ApiKeyPatternRule;
use GruffPhp\Rules\SensitiveData\AwsAccessKeyRule;
use GruffPhp\Rules\SensitiveData\DatabaseUrlPasswordRule;
use GruffPhp\Rules\SensitiveData\GcpServiceAccountKeyRule;
use GruffPhp\Rules\SensitiveData\JwtTokenRule;
use GruffPhp\Rules\SensitiveData\PiiTestFixtureRule;
use GruffPhp\Rules\SensitiveData\PrivateKeyRule;
use GruffPhp\Rules\Shared\ProjectRuleAccumulator;
use GruffPhp\Rules\Shared\ProjectSourceTextRuleAccumulator;
use GruffPhp\Rules\Shared\RuleRunnerObserver;
use GruffPhp\Rules\Size\ClassLengthRule;
use GruffPhp\Rules\Size\FileLengthRule;
use GruffPhp\Rules\Size\MethodLengthRule;
use GruffPhp\Rules\Size\ParameterCountRule;
use GruffPhp\Rules\Size\PropertyCountRule;
use GruffPhp\Rules\Size\PublicMethodCountRule;
use GruffPhp\Rules\TestQuality\DataProviderAnnotationRule;
use GruffPhp\Rules\TestQuality\EmptyDataProviderRule;
use GruffPhp\Rules\TestQuality\DiscardedCheckRule;
use GruffPhp\Rules\TestQuality\ExceptionTypeOnlyRule;
use GruffPhp\Rules\TestQuality\GlobalStateMutationRule;
use GruffPhp\Rules\TestQuality\LoopAssertionWithoutMessageRule;
use GruffPhp\Rules\TestQuality\MockingDomainObjectRule;
use GruffPhp\Rules\TestQuality\NoAssertionsRule;
use GruffPhp\Rules\TestQuality\PhpUnitCoverageSourceMissingRule;
use GruffPhp\Rules\TestQuality\PhpUnitDeprecationsNotFatalRule;
use GruffPhp\Rules\TestQuality\PhpUnitStrictFlagsMissingRule;
use GruffPhp\Rules\TestQuality\PrivateReflectionRule;
use GruffPhp\Rules\TestQuality\RepeatedStructureMissingDataProviderRule;
use GruffPhp\Rules\TestQuality\StaticAnalysisRedundantTestRule;
use GruffPhp\Rules\TestQuality\SutNotCalledRule;
use GruffPhp\Rules\TestQuality\TestdoxReadabilityRule;
use GruffPhp\Rules\TestQuality\TestLongerThanSutRule;
use GruffPhp\Rules\TestQuality\TestNamingConsistencyRule as TestQualityNamingConsistencyRule;
use GruffPhp\Rules\TestQuality\TrivialSnapshotRule;
use GruffPhp\Rules\Waste\CommentedOutCodeRule;
use GruffPhp\Rules\Waste\EmptyMethodRule;
use GruffPhp\Rules\Waste\UnreachableCodeRule;
use GruffPhp\Rules\Waste\UnusedImportRule;
use InvalidArgumentException;
use PhpParser\Node\Stmt\ClassLike;
use WeakMap;

/**
 * Owns the built-in rule catalogue and executes enabled rules during `analyse`, `summary`, `report`, and `hook`.
 *
 * Callers use this registry to validate configured rule IDs, resolve retired aliases, and discover which static pillars are active.
 *
 * Execution responsibilities:
 * - Resolves enabled rules from `AnalysisConfig` and memoises each config's filtered rule set.
 * - Supports both one-shot `analyse()` and streaming per-unit passes to keep peak memory low on large projects.
 * - Deduplicates overlapping findings and sorts surviving findings into canonical report order.
 */
final class RuleRegistry
{
    /**
     * Rule priority for overlapping naming findings on the same identifier.
     *
     * Lower numbers win. The order encodes the documented deferral contract for overlapping naming rules.
     */
    private const NAMING_RULE_PRIORITY = [
        'naming.class-file-mismatch' => 0,
        'naming.confusing-name' => 1,
        'naming.identifier-quality' => 4,
        'naming.short-variable' => 7,
        'naming.abbreviation-allowlist' => 8,
    ];

    /**
     * Rules about a file that stay silent when the rule about its only class, given as the key, asks for the same edit.
     * FAMILY-CONTRACT.md section 13c owns this list (search: `One class, one finding`).
     */
    private const FILE_RULE_BY_CLASS_RULE = [
        MissingClassPhpdocRule::ID => MissingFilePhpdocRule::ID,
        ClassLengthRule::ID => FileLengthRule::ID,
    ];

    /**
     * Retired rule ids and the ids that replaced them, so a config, flag or 0.5 baseline written before a rename keeps working.
     */
    private const RULE_ID_ALIASES = [
        MissingPhpdocRule::LEGACY_ID => MissingPhpdocRule::ID,
    ];

    /** @var array<string, RuleInterface|ProjectRuleInterface> */
    private readonly array $rules;

    /**
     * Rule definitions captured once at construction, keyed by rule id in registry order.
     *
     * Calling `definition()` rebuilds a RuleDefinition (with its regex validation) every time, so enabled-rule filters read this snapshot instead.
     *
     * @var array<string, RuleDefinition>
     */
    private readonly array $definitions;

    /**
     * Enabled-rule lists memoised per AnalysisConfig instance.
     *
     * AnalysisConfig is immutable (every `with*()` returns a new instance), so object identity is a sound cache key and WeakMap avoids leaks.
     *
     * @var WeakMap<AnalysisConfig, list<RuleInterface|ProjectRuleInterface>>
     */
    private readonly WeakMap $enabledRulesByConfig;

    /**
     * Indexes rule instances by id for ordered lookup.
     *
     * @param list<RuleInterface|ProjectRuleInterface> $rules - Rule instances to index by id.
     *
     * @throws InvalidArgumentException - When two rules declare the same id.
     */
    public function __construct(array $rules)
    {
        $indexedRules       = [];
        $indexedDefinitions = [];

        // Index each supplied rule and snapshot its metadata while guarding against duplicate rule IDs.
        foreach ($rules as $rule) {
            $definition = $rule->definition();
            $id         = $definition->id;

            // A second rule claiming an id already taken is a registration bug.
            if (isset($indexedRules[$id])) {
                throw new InvalidArgumentException(sprintf('Duplicate rule id "%s".', $id));
            }

            $indexedRules[$id]       = $rule;
            $indexedDefinitions[$id] = $definition;
        }

        ksort($indexedRules, SORT_STRING);
        ksort($indexedDefinitions, SORT_STRING);
        $this->rules                = $indexedRules;
        $this->definitions          = $indexedDefinitions;
        $this->enabledRulesByConfig = new WeakMap();
    }

    /**
     * Builds the default registry containing every built-in rule.
     *
     * @return self - registry pre-loaded with every built-in rule, keyed and sorted by rule id
     */
    public static function defaults(): self
    {
        return new self([
                            new CognitiveComplexityRule(),
                            new CyclomaticComplexityRule(),
                            new HalsteadVolumeRule(),
                            new MaintainabilityIndexRule(),
                            new NestingDepthRule(),
                            new UnusedPrivateConstantRule(),
                            new UnusedPrivateMethodRule(),
                            new CommentedOutCodeRule(),
                            new EmptyMethodRule(),
                            new UnreachableCodeRule(),
                            new UnusedImportRule(),
                            new AbbreviationAllowlistRule(),
                            new ClassFileMismatchRule(),
                            new ConfusingNameRule(),
                            new IdentifierQualityRule(),
                            new ShortVariableRule(),
                            new TestNamingConsistencyRule(),
                            new PublicPropertyRule(),
                            new ReadonlyPropertyCandidateRule(),
                            new ApiKeyPatternRule(),
                            new AwsAccessKeyRule(),
                            new DatabaseUrlPasswordRule(),
                            new GcpServiceAccountKeyRule(),
                            new JwtTokenRule(),
                            new PiiTestFixtureRule(),
                            new PrivateKeyRule(),
                            new DataProviderAnnotationRule(),
                            new EmptyDataProviderRule(),
                            new DiscardedCheckRule(),
                            new ExceptionTypeOnlyRule(),
                            new GlobalStateMutationRule(),
                            new LoopAssertionWithoutMessageRule(),
                            new MockingDomainObjectRule(),
                            new NoAssertionsRule(),
                            new PhpUnitCoverageSourceMissingRule(),
                            new PhpUnitDeprecationsNotFatalRule(),
                            new PhpUnitStrictFlagsMissingRule(),
                            new PrivateReflectionRule(),
                            new RepeatedStructureMissingDataProviderRule(),
                            new StaticAnalysisRedundantTestRule(),
                            new SutNotCalledRule(),
                            new TestLongerThanSutRule(),
                            new TestQualityNamingConsistencyRule(),
                            new TestdoxReadabilityRule(),
                            new TrivialSnapshotRule(),
                            ...self::securityRules(),
                            ...self::documentationAndSizeRules(),
                        ]);
    }

    /**
     * Supplies security rule instances for the built-in registry.
     *
     * @return list<RuleInterface> - The security portion of the default rule list.
     */
    private static function securityRules(): array
    {
        return [
            new DebugModeEnabledRule(),
            new DependencyComposerScriptRule(),
            new DisabledSslVerificationRule(),
            new ErrorSuppressionRule(),
            new ExtractCompactUserInputRule(),
            new HeaderInjectionRule(),
            new JwtVerifyBypassRule(),
            new PermissiveCorsRule(),
            new PlaintextTransportLiteralRule(),
            new RequestControlledUrlRule(),
            new SilentCatchRule(),
            new UnsafeArchiveExtractionRule(),
            new UnsafeXmlLoadingRule(),
        ];
    }

    /**
     * Supplies documentation and size rule instances for the built-in registry.
     *
     * @return list<RuleInterface> - The documentation and size portion of the default rule list.
     */
    private static function documentationAndSizeRules(): array
    {
        return [
            new MissingClassPhpdocRule(),
            new MissingConstantPhpdocRule(),
            new MissingFilePhpdocRule(),
            new MissingParamTagRule(),
            new MissingPropertyPhpdocRule(),
            new MissingPhpdocRule(),
            new MissingReadmeRule(),
            new MissingReturnTagRule(),
            new MissingThrowsTagRule(),
            new ParamCommentRule(),
            new RegexCommentRule(),
            new ReturnCommentRule(),
            new TodoDensityRule(),
            new BarePhpdocTagsRule(),
            new VarAnnotationDescriptionRule(),
            new ClassLengthRule(),
            new FileLengthRule(),
            new MethodLengthRule(),
            new ParameterCountRule(),
            new PropertyCountRule(),
            new PublicMethodCountRule(),
        ];
    }

    /**
     * Lists every registered rule in execution order.
     *
     * @return list<RuleInterface|ProjectRuleInterface> - all registered rules, id-sorted ascending; empty when none were registered
     */
    public function all(): array
    {
        return array_values($this->rules);
    }

    /**
     * Maps a retired rule id to the id that replaced it, so every caller compares against the current name.
     * For example, `--exclude-rule docs.missing-public-phpdoc` excludes `docs.missing-phpdoc`.
     *
     * @param string $ruleId - Rule identifier as the user typed it or a stored file recorded it.
     *
     * @return string - the replacing id for a retired alias; the input unchanged for every other id, including a typo
     */
    public static function canonicalRuleId(string $ruleId): string
    {
        return self::RULE_ID_ALIASES[$ruleId] ?? $ruleId;
    }

    /**
     * Reports whether a rule id is registered, counting a retired alias as its replacement.
     *
     * @param string $ruleId - Rule identifier to check.
     *
     * @return bool - true when a rule with this id, or the id this alias names, is registered; false for unknown or misspelled ids
     */
    public function has(string $ruleId): bool
    {
        return isset($this->rules[self::canonicalRuleId($ruleId)]);
    }

    /**
     * Returns the requested rule ids that are not registered.
     *
     * @param list<string> $ruleIds - Rule identifiers to validate.
     *
     * @return list<string> - Unknown ids in first-seen order, de-duplicated.
     */
    public function unknownRuleIds(array $ruleIds): array
    {
        $unknown = [];
        // Check every caller-supplied rule ID so misspelled flags or config entries fail loudly.
        foreach ($ruleIds as $ruleId) {
            // Skip duplicates and known IDs (including retired aliases mapped by has()).
            if (isset($unknown[$ruleId]) || $this->has($ruleId)) {
                continue;
            }

            $unknown[$ruleId] = true;
        }

        return array_keys($unknown);
    }

    /**
     * Returns a registered rule by id, resolving a retired alias to its replacement.
     *
     * @param string $ruleId - Rule identifier to look up.
     *
     * @return RuleInterface|ProjectRuleInterface - the shared registered rule instance resolved from this id; never null (throws on miss)
     * @throws InvalidArgumentException - When the rule id is unknown.
     */
    public function get(string $ruleId): RuleInterface|ProjectRuleInterface
    {
        return $this->rules[self::canonicalRuleId($ruleId)]
               ?? throw new InvalidArgumentException(sprintf('Unknown rule id "%s".', $ruleId));
    }

    /**
     * Returns the rules enabled by the effective analysis config.
     *
     * @param AnalysisConfig $config - Config used to filter registered rules.
     *
     * @return list<RuleInterface|ProjectRuleInterface> - Rules allowed by both config filters in registry order; empty when all are disabled.
     */
    public function enabledRules(AnalysisConfig $config): array
    {
        return $this->enabledRulesByConfig[$config] ??= $this->filterEnabledRules($config);
    }

    /**
     * Returns the static pillars reachable by at least one enabled rule under the effective config.
     * Preserves profile pillar order when a profile narrows scoring, or canonical static order otherwise.
     *
     * @param AnalysisConfig    $config         - Config governing enabled rules and rule selection.
     * @param list<Pillar>|null $profilePillars - Optional profile pillar restriction; null keeps every enabled static pillar.
     *
     * @return list<Pillar> - Reachable static pillars in score order; empty when no static rule is enabled.
     */
    public function enabledStaticPillars(AnalysisConfig $config, ?array $profilePillars = null): array
    {
        $enabledByValue = [];

        // Mark each static pillar that at least one enabled rule can emit findings into.
        foreach ($this->enabledRules($config) as $rule) {
            $pillar = $rule->definition()->pillar;

            // Mutation scoring is attached separately only when the caller supplies an Infection report.
            if ($pillar === Pillar::Mutation) {
                continue;
            }

            $enabledByValue[$pillar->value] = $pillar;
        }

        // Preserve profile ordering when a profile narrows the scored pillar set (for example, --profile=security).
        if ($profilePillars !== null) {
            $matched = [];

            // Keep only profile pillars that still have at least one enabled rule under the user's config.
            foreach ($profilePillars as $pillar) {
                // Omit pillars the user disabled via config or --exclude-rule so they do not inflate the profile score.
                if (isset($enabledByValue[$pillar->value])) {
                    $matched[] = $pillar;
                }
            }

            return $matched;
        }

        $ordered = [];

        // Emit built-in static pillars in canonical report order so every report displays pillars consistently.
        foreach (ScoreCalculator::staticPillarOrder() as $pillar) {
            // Include the pillar only when at least one of its rules actually ran in this scan.
            if (isset($enabledByValue[$pillar->value])) {
                $ordered[] = $pillar;
            }
        }

        // Retain any enabled pillar outside the built-in static list (for example, a custom rule pillar).
        foreach ($enabledByValue as $pillar) {
            // Append non-standard pillars after the canonical static list without duplicating entries.
            if (!in_array($pillar, $ordered, true)) {
                $ordered[] = $pillar;
            }
        }

        return $ordered;
    }

    /**
     * Filters the registered rules down to the set the config enables.
     *
     * @param AnalysisConfig $config - Config used to filter registered rules.
     *
     * @return list<RuleInterface|ProjectRuleInterface> - Rules allowed by both config filters in registry order; empty when all are disabled.
     */
    private function filterEnabledRules(AnalysisConfig $config): array
    {
        $selection    = $config->ruleSelection();
        $enabledRules = [];

        // Keep only rules enabled by per-rule settings and permitted by the active selection or profile.
        foreach ($this->definitions as $ruleId => $definition) {
            // A rule must pass both its own enabled toggle and any selection/profile filter before running.
            if ($config->ruleSettings($ruleId)->enabled && $selection->allows($definition)) {
                $enabledRules[] = $this->rules[$ruleId];
            }
        }

        return $enabledRules;
    }

    /**
     * Reports whether the effective config enables at least one project-level rule.
     *
     * @param AnalysisConfig $config - Config used to filter registered rules.
     *
     * @return bool - true when at least one enabled rule needs whole-project context; false when a per-unit pass suffices
     */
    public function hasEnabledProjectRules(AnalysisConfig $config): bool
    {
        // Check enabled rules to see whether any require whole-project context beyond a single file.
        foreach ($this->enabledRules($config) as $rule) {
            // One enabled project rule means callers must feed project context instead of only target files.
            if ($rule instanceof ProjectRuleInterface) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the enabled rule ids whose findings come from project-wide analysis.
     *
     * @param AnalysisConfig $config - Config used to filter registered rules.
     *
     * @return list<string> - Enabled ProjectRuleInterface ids in registry order; empty when only file-level rules are enabled.
     */
    public function enabledProjectRuleIds(AnalysisConfig $config): array
    {
        $ruleIds = [];

        // Collect each enabled project-wide rule ID in deterministic registry order.
        foreach ($this->enabledRules($config) as $rule) {
            // Only whole-project rules belong in the project-rule list shown for scoped runs.
            if ($rule instanceof ProjectRuleInterface) {
                $ruleIds[] = $rule->definition()->id;
            }
        }

        return $ruleIds;
    }

    /**
     * Reports whether enabled rules can run unit by unit without buffering the full project.
     * This requires every enabled project rule to implement ProjectRuleAccumulator; per-unit rules already qualify.
     *
     * @param RuleContext $ruleContext - Supplies the config used to select enabled rules.
     *
     * @return bool - true when the run can stream unit-by-unit; false when a legacy project rule forces buffering all units
     */
    public function supportsStreaming(RuleContext $ruleContext): bool
    {
        // Inspect enabled rules to confirm none require the full project AST buffered in memory at once.
        foreach ($this->enabledRules($ruleContext->config) as $rule) {
            // Any non-streaming project rule forces the runner to fall back to the buffered analysis path.
            if ($rule instanceof ProjectRuleInterface && !$rule instanceof ProjectRuleAccumulator) {
                return false;
            }
        }

        return true;
    }

    /**
     * Initialises the project-rule accumulators before a streaming analysis pass.
     *
     * @param RuleContext $ruleContext - Supplies config and state to each enabled accumulator.
     *
     * @return void - Enabled accumulators are prepared for a new project.
     */
    public function beginStreaming(RuleContext $ruleContext): void
    {
        // Reset every enabled streaming project rule before feeding parsed files into this run.
        foreach ($this->enabledRules($ruleContext->config) as $rule) {
            // Per-unit rules are stateless, so only accumulators need a start-of-project reset.
            if ($rule instanceof ProjectRuleAccumulator) {
                $rule->startProject($ruleContext);
            }
        }
    }

    /**
     * Processes one unit through eligible enabled per-unit rules and streaming accumulators.
     * Use between beginStreaming() and endStreaming() when callers process and release units one at a time.
     *
     * @param AnalysisUnit            $analysisUnit       - Parsed unit to analyse.
     * @param RuleContext             $ruleContext        - Supplies config and state to per-unit rules and accumulators.
     * @param RuleRunnerObserver|null $ruleRunnerObserver - Optional per-rule timing hook.
     *
     * @return list<Finding> - file-scoped findings for this unit only; accumulator output is deferred to endStreaming()
     */
    public function analyseUnit(
        AnalysisUnit        $analysisUnit,
        RuleContext         $ruleContext,
        ?RuleRunnerObserver $ruleRunnerObserver = null,
    ): array {
        $findings = $this->runPerUnitRules($analysisUnit, $ruleContext, $ruleRunnerObserver);
        $this->accumulateForUnit($analysisUnit, $ruleContext, $ruleRunnerObserver);

        return $findings;
    }

    /**
     * Runs only the per-unit (file-scoped) rules against a single unit.
     *
     * @param AnalysisUnit            $analysisUnit       - Parsed unit to analyse.
     * @param RuleContext             $ruleContext        - Supplies config and state to each selected per-unit rule.
     * @param RuleRunnerObserver|null $ruleRunnerObserver - Optional per-rule timing hook.
     *
     * @return list<Finding> - findings from per-unit rules in rule-execution order, without repeated file findings, not yet deduped or final-sorted
     */
    private function runPerUnitRules(
        AnalysisUnit        $analysisUnit,
        RuleContext         $ruleContext,
        ?RuleRunnerObserver $ruleRunnerObserver,
    ): array {
        // A file that failed to parse produces no per-unit findings because its AST is unreliable.
        if ($analysisUnit->hasParseErrors()) {
            return [];
        }

        $findings = [];
        $isPhp    = $analysisUnit->file->isPhp();

        // Non-PHP and deep-scan-bounded units run only rules that do not require a complete PHP AST.
        foreach ($this->enabledRules($ruleContext->config) as $rule) {
            // Skip project-only rules here; they run through the streaming or legacy project pass.
            if (!$rule instanceof RuleInterface) {
                continue;
            }

            // Non-PHP files (such as YAML or env fixtures) can only run source-text scanners.
            if (!$isPhp && !$rule instanceof SourceTextRuleInterface) {
                continue;
            }

            // Oversized files skipped by deep AST parsing still run source-text rules and file-length checks.
            if ($analysisUnit->isDeepScanBounded()
                && !$rule instanceof SourceTextRuleInterface
                && !$rule instanceof FileLengthRule
            ) {
                continue;
            }

            // Fast path when no profiling observer is attached (the default CLI run).
            if ($ruleRunnerObserver === null) {
                array_push($findings, ...$rule->analyse($analysisUnit, $ruleContext));
                continue;
            }

            $ruleId       = $rule->definition()->id;
            $started      = hrtime(true);
            $ruleFindings = $rule->analyse($analysisUnit, $ruleContext);
            $ruleRunnerObserver->onRuleExecuted($ruleId, hrtime(true) - $started);
            array_push($findings, ...$ruleFindings);
        }

        return $this->withoutRepeatedFileFindings($analysisUnit, $findings);
    }

    /**
     * Drops a finding about the file when a finding about its only class asks for the same edit.
     * One docblock above the class settles both, and so does splitting the class. Findings with different severities both stay.
     * A class inside an `if` or a function keeps both, because `docs.missing-file-phpdoc` does not accept its docblock.
     *
     * @param AnalysisUnit  $analysisUnit - File whose declarations are counted.
     * @param list<Finding> $findings     - Findings of all per-unit rules for that file.
     *
     * @return list<Finding> - The other findings in their order; all of them unless the file declares exactly one class.
     */
    private function withoutRepeatedFileFindings(AnalysisUnit $analysisUnit, array $findings): array
    {
        $declarations = array_values(array_filter(
            NodeIndex::nodesOf($analysisUnit, ClassLike::class),
            static fn(ClassLike $classLike): bool => $classLike->name !== null,
        ));

        if (count($declarations) !== 1 || !in_array($declarations[0], $analysisUnit->topLevelStatements(), true)) {
            return $findings;
        }

        $className = (string)$declarations[0]->name;
        $repeated  = [];

        foreach ($findings as $finding) {
            $fileRuleId = self::FILE_RULE_BY_CLASS_RULE[$finding->ruleId] ?? null;
            // An anonymous class can be too long as well, and splitting it does not settle the file.
            if ($fileRuleId !== null && $finding->symbol === $className) {
                $repeated[$fileRuleId] = $finding->severity;
            }
        }

        return array_values(array_filter(
            $findings,
            static fn(Finding $finding): bool => ($repeated[$finding->ruleId] ?? null) !== $finding->severity,
        ));
    }

    /**
     * Feeds a parseable unit to each compatible enabled streaming accumulator.
     *
     * @param AnalysisUnit            $analysisUnit       - Parsed unit to accumulate.
     * @param RuleContext             $ruleContext        - Supplies config and state to each selected accumulator.
     * @param RuleRunnerObserver|null $ruleRunnerObserver - Optional per-rule timing hook.
     *
     * @return void - The eligible accumulators receive the unit directly.
     */
    private function accumulateForUnit(
        AnalysisUnit        $analysisUnit,
        RuleContext         $ruleContext,
        ?RuleRunnerObserver $ruleRunnerObserver,
    ): void {
        // A file that failed to parse contributes nothing to the accumulators.
        if ($analysisUnit->hasParseErrors()) {
            return;
        }

        $isPhp = $analysisUnit->file->isPhp();
        // Non-PHP and deep-scan-bounded units contribute only to source-text accumulators.
        foreach ($this->enabledRules($ruleContext->config) as $rule) {
            // Skip per-unit rules and legacy project rules during the streaming accumulation pass.
            if (!$rule instanceof ProjectRuleAccumulator) {
                continue;
            }

            // Non-PHP files only feed accumulators that scan raw text rather than PHP AST nodes.
            if (!$isPhp && !$rule instanceof ProjectSourceTextRuleAccumulator) {
                continue;
            }

            // Bounded oversized files have no AST, so only source-text accumulators can inspect them.
            if ($analysisUnit->isDeepScanBounded() && !$rule instanceof ProjectSourceTextRuleAccumulator) {
                continue;
            }

            // Fast path when no per-rule profiling observer is active.
            if ($ruleRunnerObserver === null) {
                $rule->accumulate($analysisUnit, $ruleContext);
                continue;
            }

            $ruleId  = $rule->definition()->id;
            $started = hrtime(true);
            $rule->accumulate($analysisUnit, $ruleContext);
            $ruleRunnerObserver->onRuleExecuted($ruleId, hrtime(true) - $started);
        }
    }

    /**
     * Finalises the project-rule accumulators and returns their findings after streaming completes.
     *
     * @param RuleContext             $ruleContext        - Context used to select and flush each enabled accumulator.
     * @param RuleRunnerObserver|null $ruleRunnerObserver - Optional per-rule timing hook; null skips per-rule timing.
     *
     * @return list<Finding> - project-level findings flushed from accumulator state; empty when no accumulators ran or matched
     */
    public function endStreaming(
        RuleContext         $ruleContext,
        ?RuleRunnerObserver $ruleRunnerObserver = null,
    ): array {
        $findings = [];

        // Flush every enabled streaming project rule once all files have been accumulated.
        foreach ($this->enabledRules($ruleContext->config) as $rule) {
            // Only streaming project accumulators hold deferred project-wide findings.
            if (!$rule instanceof ProjectRuleAccumulator) {
                continue;
            }

            // Fast path when no profiling observer is attached.
            if ($ruleRunnerObserver === null) {
                array_push($findings, ...$rule->finishProject($ruleContext));
                continue;
            }

            $ruleId          = $rule->definition()->id;
            $started         = hrtime(true);
            $projectFindings = $rule->finishProject($ruleContext);
            $ruleRunnerObserver->onRuleExecuted($ruleId, hrtime(true) - $started);
            array_push($findings, ...$projectFindings);
        }

        return $findings;
    }

    /**
     * Deduplicates and orders findings collected from analyseUnit() and endStreaming().
     * Call once after a caller-driven streaming pass to match analyse() output ordering and deduplication.
     *
     * @param list<Finding> $findings - Raw findings collected by the streaming analysis path.
     *
     * @return list<Finding> - deduped findings in canonical report order (file, line, rule id, message); empty when no findings survive
     */
    public function finalizeFindings(array $findings): array
    {
        $findings = $this->deduplicateNamingFindings($this->deduplicateFindings($findings));

        usort(
            $findings,
            static fn(Finding $leftFinding, Finding $rightFinding): int => [
                                                                               $leftFinding->filePath,
                                                                               $leftFinding->line ?? 0,
                                                                               $leftFinding->ruleId,
                                                                               $leftFinding->message,
                                                                           ] <=> [
                                                                               $rightFinding->filePath,
                                                                               $rightFinding->line ?? 0,
                                                                               $rightFinding->ruleId,
                                                                               $rightFinding->message,
                                                                           ],
        );

        return $findings;
    }

    /**
     * Runs all enabled file and project rules against parsed units.
     *
     * @param list<AnalysisUnit>      $units                           - Parsed units to analyse with file-scoped rules.
     * @param RuleContext             $ruleContext                     - Project rule context that also supplies the root and config for file rules.
     * @param list<AnalysisUnit>|null $projectUnits                    - Separate project-rule units; null reuses $units for project analysis.
     * @param RuleRunnerObserver|null $ruleRunnerObserver              - Optional per-rule timing hook; default analyse runs leave this null.
     * @param bool                    $shouldReleaseUnitsAfterAnalysis - Requests release when no separate project units or legacy rule needs them.
     *
     * @return list<Finding> - all per-unit, accumulator, and legacy project findings, deduped and in canonical report order
     */
    public function analyse(
        array               $units,
        RuleContext         $ruleContext,
        ?array              $projectUnits = null,
        ?RuleRunnerObserver $ruleRunnerObserver = null,
        bool                $shouldReleaseUnitsAfterAnalysis = false,
    ): array {
        $legacyProjectRules = $this->legacyProjectRules($ruleContext);
        $canReleaseUnits    = $shouldReleaseUnitsAfterAnalysis
                              && $legacyProjectRules === []
                              && $projectUnits === null;

        $this->beginStreaming($ruleContext);

        // Only target files contribute trait references. Extra files supplied for project rules cannot clear a warning in a scoped scan.
        $traitUsage  = new TraitMemberUsage();
        $parents     = $ruleContext->parents ?? new ParentDeclarations($ruleContext->projectRoot);
        $fileContext = new RuleContext($ruleContext->projectRoot, $ruleContext->config, $traitUsage, $parents);
        $findings    = [];
        // Run per-unit rules on every target unit, streaming into accumulators and freeing memory when safe.
        foreach ($units as $unit) {
            array_push($findings, ...$this->runPerUnitRules($unit, $fileContext, $ruleRunnerObserver));
            // When no separate project unit list was supplied, target units double as project context.
            if ($projectUnits === null) {
                $this->accumulateForUnit($unit, $ruleContext, $ruleRunnerObserver);
            }
            // Free AST caches right after analysing each unit to keep large repo scans within memory limits.
            if ($canReleaseUnits) {
                NodeIndex::evictUnit($unit);
                SubstantiveLineCounter::evictUnit($unit);
                $unit->release();
            }
        }

        // Scoped runs (such as diff or single-file scans) supply a broader project unit list for whole-project rules.
        if ($projectUnits !== null) {
            // Feed each context unit so project-level rules see cross-file symbols outside the diff.
            foreach ($projectUnits as $contextUnit) {
                $this->accumulateForUnit($contextUnit, $ruleContext, $ruleRunnerObserver);
            }
        }

        array_push($findings, ...$this->endStreaming($ruleContext, $ruleRunnerObserver));

        // Legacy project rules still need the whole unit list handed to them at once.
        if ($legacyProjectRules !== []) {
            array_push($findings, ...$this->runLegacyProjectRules(
                $legacyProjectRules,
                $projectUnits ?? $units,
                $ruleContext,
                $ruleRunnerObserver,
            ));
        }

        return $this->finalizeFindings(TraitMemberUsage::resolve($findings, $traitUsage->facts()));
    }

    /**
     * Returns the enabled project rules that still need the full unit list.
     *
     * @param RuleContext $ruleContext - Supplies the config used to select rules without accumulator support.
     *
     * @return list<ProjectRuleInterface> - Enabled project rules without accumulator support; empty when every project rule can stream.
     */
    private function legacyProjectRules(RuleContext $ruleContext): array
    {
        $rules = [];
        // Collect enabled project rules that have not been migrated to the streaming accumulator interface.
        foreach ($this->enabledRules($ruleContext->config) as $rule) {
            // Keep only whole-project rules that cannot process files incrementally.
            if ($rule instanceof ProjectRuleInterface && !$rule instanceof ProjectRuleAccumulator) {
                $rules[] = $rule;
            }
        }

        return $rules;
    }

    /**
     * Runs the project-level rules that need the full analysis context.
     *
     * @param list<ProjectRuleInterface> $rules              - Project rules to run.
     * @param list<AnalysisUnit>         $contextUnits       - Candidate units available to project rules.
     * @param RuleContext                $ruleContext        - Context passed to each supplied project rule during analysis.
     * @param RuleRunnerObserver|null    $ruleRunnerObserver - Optional per-rule timing hook; null skips per-rule timing.
     *
     * @return list<Finding> - findings from the supplied legacy project rules; empty when no parse-clean, unbounded PHP units remain eligible
     */
    private function runLegacyProjectRules(
        array               $rules,
        array               $contextUnits,
        RuleContext         $ruleContext,
        ?RuleRunnerObserver $ruleRunnerObserver,
    ): array {
        $analyseableUnits = array_values(array_filter(
                                             $contextUnits,
                                             static fn(AnalysisUnit $analysisUnit): bool => !$analysisUnit->hasParseErrors()
                                                 && !$analysisUnit->isDeepScanBounded()
                                                 && $analysisUnit->file->isPhp(),
                                         ));

        // Without a parse-clean PHP unit eligible for deep analysis, project rules have nothing to inspect.
        if ($analyseableUnits === []) {
            return [];
        }

        $findings = [];
        // Execute each legacy project rule against the full set of parse-clean PHP units.
        foreach ($rules as $rule) {
            // Fast path when no profiling observer is attached.
            if ($ruleRunnerObserver === null) {
                array_push($findings, ...$rule->analyseProject($analyseableUnits, $ruleContext));
                continue;
            }

            $ruleId          = $rule->definition()->id;
            $started         = hrtime(true);
            $projectFindings = $rule->analyseProject($analyseableUnits, $ruleContext);
            $ruleRunnerObserver->onRuleExecuted($ruleId, hrtime(true) - $started);
            array_push($findings, ...$projectFindings);
        }

        return $findings;
    }

    /**
     * Collapses findings that share a full reporting identity, keeping the first occurrence.
     *
     * @param list<Finding> $findings - Findings to collapse by full reporting identity.
     *
     * @return list<Finding> - input order preserved with later exact-identity duplicates dropped (first occurrence wins)
     */
    private function deduplicateFindings(array $findings): array
    {
        $seen           = [];
        $uniqueFindings = [];

        // Keep only the first finding for each exact rule, location, symbol, message, and metadata tuple.
        foreach ($findings as $finding) {
            $key = implode("\0", [
                $finding->ruleId,
                $finding->filePath,
                (string)($finding->line ?? ''),
                (string)($finding->endLine ?? ''),
                (string)($finding->column ?? ''),
                $finding->symbol ?? '',
                $finding->message,
                $finding->metadata === [] ? '' : serialize($finding->metadata),
            ]);

            // An exact-identity repeat is dropped so the report shows each finding once.
            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key]       = true;
            $uniqueFindings[] = $finding;
        }

        return $uniqueFindings;
    }

    /**
     * Keeps only the highest-priority naming finding when multiple naming rules
     * report the same identifier at the same source location.
     *
     * @param list<Finding> $findings - Findings that may contain overlapping naming reports.
     *
     * @return list<Finding> - relative order preserved, keeping only the highest-priority naming finding per overlapping identifier
     */
    private function deduplicateNamingFindings(array $findings): array
    {
        $bestByIdentifier = [];
        $selectedIndexes  = [];

        // Partition non-overlapping findings straight through while picking the highest-priority naming rule per identifier.
        foreach ($findings as $index => $finding) {
            $key = $this->namingOverlapKey($finding);
            // Non-naming findings or findings without an identifier never collide here, so keep them immediately.
            if ($key === null) {
                $selectedIndexes[$index] = true;
                continue;
            }

            $priority = self::NAMING_RULE_PRIORITY[$finding->ruleId];
            // Prefer the lower numeric priority rank (more specific naming rule) for the same identifier location.
            if (!isset($bestByIdentifier[$key]) || $priority < $bestByIdentifier[$key]['priority']) {
                $bestByIdentifier[$key] = ['index' => $index, 'priority' => $priority];
            }
        }

        // Restore each winning naming finding's original index so report ordering remains predictable.
        foreach ($bestByIdentifier as $selected) {
            $selectedIndexes[$selected['index']] = true;
        }

        ksort($selectedIndexes, SORT_NUMERIC);

        return array_values(array_intersect_key($findings, $selectedIndexes));
    }

    /**
     * Builds the cross-rule identifier key used to collapse duplicate naming findings.
     *
     * @param Finding $finding - Finding to classify for naming-rule overlap.
     *
     * @return string|null - overlap-bucket key (file, line, column, symbol, identifier); null when the finding cannot participate in naming dedup
     */
    private function namingOverlapKey(Finding $finding): ?string
    {
        // Findings outside the naming overlap priority map are never merged with other rules.
        if (!isset(self::NAMING_RULE_PRIORITY[$finding->ruleId])) {
            return null;
        }

        $identifierName = $this->findingIdentifierName($finding);
        // Without an identifier name to compare, two naming findings cannot be proven to describe the same symbol.
        if ($identifierName === null) {
            return null;
        }

        return implode("\0", [
            $finding->filePath,
            (string)($finding->line ?? ''),
            (string)($finding->column ?? ''),
            $finding->symbol ?? '',
            strtolower($identifierName),
        ]);
    }

    /**
     * Returns the identifier name from finding metadata.
     *
     * @param Finding $finding - Finding whose metadata may carry an identifier.
     *
     * @return string|null - identifier from metadata, falling back to the finding symbol; null when neither is present
     */
    private function findingIdentifierName(Finding $finding): ?string
    {
        // Check naming-rule metadata keys in preference order before falling back to the enclosing symbol.
        foreach (['identifierName', 'variable', 'parameter'] as $metadataKey) {
            $metadataValue = $finding->metadata[$metadataKey] ?? null;
            // Use the first populated string metadata key so cross-rule naming dedup compares the exact identifier.
            if (is_string($metadataValue)) {
                return $metadataValue;
            }
        }

        return $finding->symbol;
    }
}

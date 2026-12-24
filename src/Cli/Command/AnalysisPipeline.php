<?php

declare(strict_types=1);

namespace GruffPhp\Cli\Command;

use GruffPhp\Engine\Analysis\InlineSuppressionFilter;
use GruffPhp\Engine\Analysis\SensitiveExclusionFilter;
use GruffPhp\Engine\Analysis\SensitiveExclusionSummary;
use GruffPhp\Engine\Cache\AnalysisFingerprint;
use GruffPhp\Engine\Cache\ResultCache;
use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Cli\Application;
use GruffPhp\Results\Diff\DiffResult;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Rules\Shared\RuleRunnerObserver;
use Closure;
use GruffPhp\Engine\Source\SourceDiscoveryResult;

/**
 * Runs source discovery, parsing and rules for the analyse and hook commands.
 *
 * Releases parsed units as it goes when the enabled rules and requested scope support streaming.
 * Uses batch analysis for reviews, changed regions, narrow project-rule scopes, or rules that need all units.
 *
 * @phpstan-type ProjectContextLoader Closure(
 *     string, AnalyseCommandOptions, AnalysisConfig, RuleRegistry, ?DiffResult, AnalysisSourceSet
 * ): list<AnalysisUnit>
 */
final class AnalysisPipeline
{
    /**
     * Resolver the legacy pipeline calls to gather whole-project rule context, so diff and review
     * runs can weigh the changed files against the rest of the codebase.
     *
     * @var ProjectContextLoader - Loads the full context needed by project rules during a review.
     */
    private readonly Closure $projectContextUnitsResolver;

    /**
     * Stores the rule registry, the project-context resolver used by the legacy pipeline, and the streaming scan's worker runner.
     *
     * @param RuleRegistry         $registry        - Registry used to execute enabled rules.
     * @param ProjectContextLoader $closure         - Loads additional units when project rules need context beyond the scan.
     * @param FileScanWorkers      $fileScanWorkers - Runs the per-file part of a streaming scan, in this process or in forked workers.
     * @param list<string>|null    $changedFiles    - Null allows all eligible files. An empty list selects none.
     */
    public function __construct(
        private readonly RuleRegistry    $registry,
        Closure                          $closure,
        private readonly FileScanWorkers $fileScanWorkers = new FileScanWorkers(),
        private readonly ?array $changedFiles = null,
    ) {
        $this->projectContextUnitsResolver = $closure;
    }

    /**
     * Chooses streaming or batch analysis and returns the findings and timings for the report.
     *
     * @param string                  $projectRoot        - Project root used for discovery and parsing.
     * @param AnalyseCommandOptions   $options            - Effective CLI analysis options.
     * @param AnalysisConfig          $config             - Effective rule and path configuration.
     * @param RuleContext             $ruleContext        - Context passed to each enabled rule.
     * @param DiffResult|null         $reviewDiff         - An active diff keeps units in memory. Null on lookup failure or when hook omits it.
     * @param list<string>|null       $analysisPaths      - Paths to analyse; null skips discovery and rule execution.
     * @param int                     $discoverStart      - Monotonic start timestamp for discovery timing.
     * @param RuleRunnerObserver|null $ruleRunnerObserver - Per-rule timing observer; null when this run isn't collecting timings.
     *
     * @return array{
     *     sources: AnalysisSourceSet,
     *     findings: list<Finding>,
     *     discoverParseNs: int,
     *     analyseNs: int,
     *     projectContextUnits: list<AnalysisUnit>,
     *     suppressions: list<SensitiveExclusionSummary>,
     *     suppressedFindings: list<array{finding: Finding, justification: string}>
     * } - Sources, filtered findings, discovery/parse and analysis timings, context units, and suppression details.
     */
    public function runAnalysis(
        string                $projectRoot,
        AnalyseCommandOptions $options,
        AnalysisConfig        $config,
        RuleContext           $ruleContext,
        ?DiffResult           $reviewDiff,
        ?array                $analysisPaths,
        int                   $discoverStart,
        ?RuleRunnerObserver   $ruleRunnerObserver,
    ): array {
        $analysisRun = $this->runPipeline(
            projectRoot:        $projectRoot,
            options:            $options,
            config:             $config,
            ruleContext:        $ruleContext,
            reviewDiff:         $reviewDiff,
            analysisPaths:      $analysisPaths,
            discoverStart:      $discoverStart,
            ruleRunnerObserver: $ruleRunnerObserver,
        );

        // Apply configured, test-path, and inline suppressions before scoring and reporting.

        $exclusionResult = (new SensitiveExclusionFilter())->apply(
            $analysisRun['findings'],
            $config->sensitiveExclusions(),
            InlineSuppressionFilter::forFiles($analysisRun['sources']->discovery->files),
        );

        return [
            'sources' => $analysisRun['sources'],
            'findings' => $exclusionResult->findings,
            'discoverParseNs' => $analysisRun['discoverParseNs'],
            'analyseNs' => $analysisRun['analyseNs'],
            'projectContextUnits' => $analysisRun['projectContextUnits'],
            'suppressions' => $exclusionResult->summaries,
            'suppressedFindings' => $exclusionResult->suppressedFindings,
        ];
    }

    /**
     * Returns raw findings from streaming or batch analysis before applying sensitive exclusions.
     *
     * @param string                  $projectRoot        - Project root used for discovery and parsing.
     * @param AnalyseCommandOptions   $options            - Effective CLI analysis options.
     * @param AnalysisConfig          $config             - Effective rule and path configuration.
     * @param RuleContext             $ruleContext        - Context passed to each enabled rule.
     * @param DiffResult|null         $reviewDiff         - An active diff keeps units in memory. Null on lookup failure or when hook omits it.
     * @param list<string>|null       $analysisPaths      - Paths to analyse; null skips discovery and rule execution.
     * @param int                     $discoverStart      - Monotonic start timestamp for discovery timing.
     * @param RuleRunnerObserver|null $ruleRunnerObserver - Per-rule timing observer; null when this run isn't collecting timings.
     *
     * @return array{
     *     sources: AnalysisSourceSet,
     *     findings: list<Finding>,
     *     discoverParseNs: int,
     *     analyseNs: int,
     *     projectContextUnits: list<AnalysisUnit>
     * } - Sources, raw findings, discovery/parse and analysis timings, and resolved project-context units.
     */
    private function runPipeline(
        string                $projectRoot,
        AnalyseCommandOptions $options,
        AnalysisConfig        $config,
        RuleContext           $ruleContext,
        ?DiffResult           $reviewDiff,
        ?array                $analysisPaths,
        int                   $discoverStart,
        ?RuleRunnerObserver   $ruleRunnerObserver,
    ): array {
        // No files are in scope; retain elapsed discovery time so the empty run still has timing metadata.


        if ($analysisPaths === null) {
            return [
                'sources' => new AnalysisSourceSet(new SourceDiscoveryResult([], [], []), [], []),
                'findings' => [],
                'discoverParseNs' => hrtime(true) - $discoverStart,
                'analyseNs' => 0,
                'projectContextUnits' => [],
            ];
        }



        // Use a per-file scan when the selected rules and view need no whole-project or declaration context.
        if ($this->canStream($projectRoot, $options, $reviewDiff, $ruleContext)) {
            return $this->runStreaming(
                projectRoot:        $projectRoot,
                options:            $options,
                config:             $config,
                ruleContext:        $ruleContext,
                analysisPaths:      $analysisPaths,
                discoverStart:      $discoverStart,
                ruleRunnerObserver: $ruleRunnerObserver,
            );
        }

        // Scope or rule requirements prevent streaming, so analyse the loaded units together.

        return $this->runLegacy(
            projectRoot:        $projectRoot,
            options:            $options,
            config:             $config,
            ruleContext:        $ruleContext,
            reviewDiff:         $reviewDiff,
            analysisPaths:      $analysisPaths,
            discoverStart:      $discoverStart,
            ruleRunnerObserver: $ruleRunnerObserver,
        );
    }

    /**
     * Reports whether this scope and its enabled rules support releasing units after analysis.
     *
     * @param string                $projectRoot - Project root requested paths resolve against.
     * @param AnalyseCommandOptions $options     - CLI options; changed-region and diff modes force the legacy path.
     * @param DiffResult|null       $reviewDiff  - An active diff keeps units in memory. Null on lookup failure or when hook omits it.
     * @param RuleContext           $ruleContext - Context whose enabled rules must all tolerate per-unit release.
     *
     * @return bool - True when review, scope, and enabled-rule constraints permit streaming.
     */
    private function canStream(
        string                $projectRoot,
        AnalyseCommandOptions $options,
        ?DiffResult           $reviewDiff,
        RuleContext           $ruleContext,
    ): bool {
        // Narrow path scopes need wider context when project rules are enabled, so those runs cannot stream.


        $requestedPaths              = (new AnalysisFindingSupport())->normaliseRequestedPaths($projectRoot, $options->paths);
        $hasNarrowProjectRuleContext = $requestedPaths !== [] && $requestedPaths !== ['.']
            && $this->registry->hasEnabledProjectRules($ruleContext->config);


        return ($reviewDiff === null || !$reviewDiff->active)
               && !$options->hasChangedRegionMode()
               && !$hasNarrowProjectRuleContext
               && $options->changeScope->diffVs === null
               && $this->registry->supportsStreaming($ruleContext);
    }

    /**
     * Streams the scan one file at a time in each process, retaining findings and any project-rule state.
     * When workers share the files, their findings and diagnostics are still joined in input order.
     *
     * @param string                  $projectRoot        - Root for discovery, parsing, and the per-project result cache.
     * @param AnalyseCommandOptions   $options            - CLI options; gate the cache and whether ignored files load.
     * @param AnalysisConfig          $config             - Ignore patterns, deep-scan budget, and cache fingerprint inputs.
     * @param RuleContext             $ruleContext        - Context the per-unit and accumulator rule passes run against.
     * @param list<string>            $analysisPaths      - Project-relative paths to discover under; never null here.
     * @param int                     $discoverStart      - Monotonic hrtime start for the discover-and-parse span.
     * @param RuleRunnerObserver|null $ruleRunnerObserver - Per-rule timing sink; null when this run isn't collecting per-rule timings.
     *
     * @return array{
     *     sources: AnalysisSourceSet,
     *     findings: list<Finding>,
     *     discoverParseNs: int,
     *     analyseNs: int,
     *     projectContextUnits: list<AnalysisUnit>
     * } - Discovered sources, final findings, nanosecond timings, and empty projectContextUnits because units are released.
     */
    private function runStreaming(
        string                $projectRoot,
        AnalyseCommandOptions $options,
        AnalysisConfig        $config,
        RuleContext           $ruleContext,
        array                 $analysisPaths,
        int                   $discoverStart,
        ?RuleRunnerObserver   $ruleRunnerObserver,
    ): array {
        $discovery = (new AnalysisSourceLoader(changedFiles: $this->changedFiles))->discover(
            $projectRoot,
            $analysisPaths,
            $options->shouldIncludeIgnored,
            $config->ignoredPathPatterns(),
        );
        $discoverParseNs = hrtime(true) - $discoverStart;
        $discoveryResult = $discovery['discovery'];
        $phpFileParser   = new PhpFileParser(registry: $this->registry);

        // Cached findings cannot replay the cross-file state collected by project rules, so those runs bypass the cache.
        // Runs larger than the entry cap bypass caching because the store cannot retain every file's result.
        $hasProjectRules = $this->registry->hasEnabledProjectRules($config);

        $cacheable = !$options->noCache
            && !$hasProjectRules
            && ResultCache::canHoldRun(count($discoveryResult->files));
        $cache       = $cacheable ? ResultCache::forProject($projectRoot) : null;
        $fingerprint = $cacheable ? AnalysisFingerprint::forRun($this->registry, $config, Application::VERSION) : null;

        $this->registry->beginStreaming($ruleContext);
        $analyseStart = hrtime(true);
        $scanner      = new StreamedFileScanner($this->registry, $phpFileParser, $config, $ruleContext, $cache, $fingerprint);
        // A worker cannot hand back what a project rule collects from its files, so those runs stay in this process.
        $scan = $this->fileScanWorkers->scan($discoveryResult->files, $scanner->scan(...), $ruleRunnerObserver, !$hasProjectRules);

        // Trim once after all writes to avoid scanning the cache directory for every stored file.
        $cache?->finalizeRun();

        $findings  = [...$scan['findings'], ...$this->registry->endStreaming($ruleContext, $ruleRunnerObserver)];
        $findings  = $this->registry->finalizeFindings($findings);
        $analyseNs = hrtime(true) - $analyseStart;
        // Discovery notes come first, then each file's notes in input order.
        $sourceDiagnostics = [...$discovery['diagnostics'], ...$scan['diagnostics']];

        return [
            'sources' => new AnalysisSourceSet($discoveryResult, [], $sourceDiagnostics, $scan['parsedPaths'], $scan['evaluatedCount']),
            'findings' => $findings,
            'discoverParseNs' => $discoverParseNs,
            'analyseNs' => $analyseNs,
            'projectContextUnits' => [],
        ];
    }

    /**
     * Loads requested sources and any wider project context for runs that cannot stream.
     * When discovery leaves no units to analyse, skip loading the rest of the project.
     * Analyses them together, then limits project-rule findings to the requested files.
     *
     * @param string                  $projectRoot        - Root for discovery and parsing of the requested paths.
     * @param AnalyseCommandOptions   $options            - CLI options forwarded to discovery and the context resolver.
     * @param AnalysisConfig          $config             - Effective config supplying ignore patterns and rule selection.
     * @param RuleContext             $ruleContext        - Context the whole-project analysis pass runs against.
     * @param DiffResult|null         $reviewDiff         - Diff for the context loader, or null when the hook omits it.
     * @param list<string>            $analysisPaths      - Project-relative paths to load and parse; never null here.
     * @param int                     $discoverStart      - Monotonic hrtime start for the discover-and-parse span.
     * @param RuleRunnerObserver|null $ruleRunnerObserver - Per-rule timing sink; null when this run isn't collecting per-rule timings.
     *
     * @return array{
     *     sources: AnalysisSourceSet,
     *     findings: list<Finding>,
     *     discoverParseNs: int,
     *     analyseNs: int,
     *     projectContextUnits: list<AnalysisUnit>
     * } - Sources, requested-file findings, discovery/parse and analysis timings, and project-context units.
     */
    private function runLegacy(
        string                $projectRoot,
        AnalyseCommandOptions $options,
        AnalysisConfig        $config,
        RuleContext           $ruleContext,
        ?DiffResult           $reviewDiff,
        array                 $analysisPaths,
        int                   $discoverStart,
        ?RuleRunnerObserver   $ruleRunnerObserver,
    ): array {
        $sources = (new AnalysisSourceLoader($this->registry, $this->changedFiles))->load(
            $projectRoot,
            $analysisPaths,
            $options->shouldIncludeIgnored,
            $config->ignoredPathPatterns(),
            $config->deepScanBudget(),
        );
        $discoverParseNs     = hrtime(true) - $discoverStart;
        $projectContextUnits = $sources->analysisUnits === [] ? [] : ($this->projectContextUnitsResolver)(
            $projectRoot,
            $options,
            $config,
            $this->registry,
            $reviewDiff,
            $sources,
        );

        $analyseStart = hrtime(true);
        $findings     = $this->registry->analyse(
                                             $sources->analysisUnits,
                                             $ruleContext,
                                             $projectContextUnits,
                                             $ruleRunnerObserver,
            shouldReleaseUnitsAfterAnalysis: true,
        );
        $findings = (new AnalysisFindingSupport())->filterProjectRuleFindingsToFiles(
            $findings,
            $this->registry->enabledProjectRuleIds($config),
            $sources->displayPaths(),
        );
        $analyseNs = hrtime(true) - $analyseStart;


        return [
            'sources' => $sources,
            'findings' => $findings,
            'discoverParseNs' => $discoverParseNs,
            'analyseNs' => $analyseNs,
            'projectContextUnits' => $projectContextUnits,
        ];
    }
}

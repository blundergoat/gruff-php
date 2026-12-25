<?php

declare(strict_types=1);

namespace GruffPhp\Cli\Command;

use GruffPhp\Engine\Analysis\RunDiagnostic;
use GruffPhp\Engine\Cache\AnalysisFingerprint;
use GruffPhp\Engine\Cache\ResultCache;
use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Parser\ParseDiagnostic;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Engine\Source\SourceDiscoveryResult;
use GruffPhp\Engine\Source\SourceFile;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\DeadCode\TraitMemberUsage;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Rules\Shared\NodeIndex;
use GruffPhp\Rules\Shared\ParentDeclarations;
use GruffPhp\Rules\Shared\RuleRunnerObserver;
use GruffPhp\Rules\Size\SubstantiveLineCounter;

/**
 * Analyses one file at a time for both single-process and parallel scans.
 * A cache hit reuses findings. Otherwise the scanner parses the file, runs the file rules and releases the syntax tree.
 *
 * Files that contribute trait references or candidate warnings bypass cache writes because the cache stores only findings.
 *
 * @phpstan-import-type MemberFact from TraitMemberUsage
 * @phpstan-type DiscoveredFiles array{discovery: SourceDiscoveryResult, diagnostics: list<RunDiagnostic>}
 * @phpstan-type FileScanOutcome array{findings: list<Finding>, diagnostics: list<RunDiagnostic>, parsed: int, evaluated: int, traitMembers?: list<MemberFact>}
 */
final readonly class StreamedFileScanner
{
    /**
     * Parent classes read so far, shared by every file this process scans.
     */
    private ParentDeclarations $parents;

    /**
     * Collects what every file of one run is analysed with.
     *
     * @param RuleRegistry             $registry      - Registry that runs the enabled rules on each parsed file.
     * @param PhpFileParser            $phpFileParser - Parser shared by every file of the run.
     * @param AnalysisConfig           $config        - Effective config supplying the deep-scan budget.
     * @param RuleContext              $ruleContext   - Context the per-file rules run against.
     * @param ResultCache|null         $cache         - Live store for this run; null when the run is uncacheable.
     * @param AnalysisFingerprint|null $fingerprint   - Run identity each file's cache key is derived from; null with no cache.
     */
    public function __construct(
        private RuleRegistry         $registry,
        private PhpFileParser        $phpFileParser,
        private AnalysisConfig       $config,
        private RuleContext          $ruleContext,
        private ?ResultCache         $cache,
        private ?AnalysisFingerprint $fingerprint,
    ) {
        $this->parents = $ruleContext->parents ?? new ParentDeclarations($ruleContext->projectRoot);
    }

    /**
     * Runs the rules on every file. The result is the same however many workers share the files.
     * Each file is released after its rules have run. Keeping them all takes gigabytes for a large project.
     *
     * @param DiscoveredFiles         $discovery          - Files to scan, with the notes from finding them.
     * @param FileScanWorkers         $fileScanWorkers    - Scans the files in this process or in forked workers.
     * @param RuleRunnerObserver|null $ruleRunnerObserver - Per-rule timing sink; null when this run isn't collecting per-rule timings.
     *
     * @return array{sources: AnalysisSourceSet, findings: list<Finding>} - Files without their syntax trees, and the findings before suppression.
     */
    public function scanAll(
        array               $discovery,
        FileScanWorkers     $fileScanWorkers = new FileScanWorkers(),
        ?RuleRunnerObserver $ruleRunnerObserver = null,
    ): array {
        $this->registry->beginStreaming($this->ruleContext);
        // A worker cannot hand back what a project rule collects from its files, so those runs stay in this process.
        $canSplit = !$this->registry->hasEnabledProjectRules($this->config);
        $scan     = $fileScanWorkers->scan($discovery['discovery']->files, $this->scan(...), $ruleRunnerObserver, $canSplit);

        // Trim once after all writes to avoid scanning the cache directory for every stored file.
        $this->cache?->finalizeRun();

        $findings = [...$scan['findings'], ...$this->registry->endStreaming($this->ruleContext, $ruleRunnerObserver)];
        // Discovery notes come first, then each file's notes in input order.
        $diagnostics = [...$discovery['diagnostics'], ...$scan['diagnostics']];

        return [
            'sources' => new AnalysisSourceSet($discovery['discovery'], [], $diagnostics, $scan['parsedPaths'], $scan['evaluatedCount']),
            'findings' => $this->registry->finalizeFindings($findings),
        ];
    }

    /**
     * Collects the results the parent needs after this file's syntax tree is released.
     *
     * @param SourceFile              $file               - Discovered file to analyse.
     * @param RuleRunnerObserver|null $ruleRunnerObserver - Per-rule timing sink; null when this run isn't collecting per-rule timings.
     *
     * @return FileScanOutcome - Findings before deduplication, diagnostics, optional trait facts and 0 or 1 for each parsed and scored count.
     */
    public function scan(SourceFile $file, ?RuleRunnerObserver $ruleRunnerObserver): array
    {
        $cached = $this->lookUpCachedFile($file);

        // An empty list is a cache hit. Budget diagnostics are derived from the current source separately.
        if ($cached['findings'] !== null) {
            $budgetDiagnostic = $cached['budgetDiagnostic'];

            return [
                'findings' => $cached['findings'],
                // A cache hit must still tell the caller when structural rules were skipped by the budget.
                'diagnostics' => $budgetDiagnostic === null ? [] : [self::runDiagnosticFor($budgetDiagnostic, $file)],
                'parsed' => 1,
                'evaluated' => self::evaluatedIncrement($file, $budgetDiagnostic !== null),
            ];
        }

        $unit = $this->phpFileParser->parse($file, $this->config->deepScanBudget());
        // A budget limit leaves the file in the parsed count but excludes it from the structural scoring denominator.
        $isParsed    = !$unit->hasParseErrors();
        $evaluated   = $isParsed ? self::evaluatedIncrement($file, $unit->isDeepScanBounded()) : 0;
        $diagnostics = [];

        // Keep nonfatal budget notes as well as fatal parse errors visible in the run report.
        foreach ($unit->diagnostics as $diagnostic) {
            $diagnostics[] = self::runDiagnosticFor($diagnostic, $file);
        }

        $traitUsage  = new TraitMemberUsage();
        $fileContext = new RuleContext($this->ruleContext->projectRoot, $this->ruleContext->config, $traitUsage, $this->parents);
        $findings    = $this->registry->analyseUnit($unit, $fileContext, $ruleRunnerObserver);
        $parentFiles = $this->parents->takeFilesUsed();

        // Removing the only read of `Totals::LIMIT` can change the warning even if the trait file is unchanged.
        if ($this->cache instanceof ResultCache && $cached['key'] !== null && $isParsed && $traitUsage->facts() === []) {
            $this->cache->put($cached['key'], $findings, $parentFiles);
        }

        NodeIndex::evictUnit($unit);
        SubstantiveLineCounter::evictUnit($unit);
        $unit->release();

        return [
            'findings' => $findings,
            'diagnostics' => $diagnostics,
            'parsed' => $isParsed ? 1 : 0,
            'evaluated' => $evaluated,
            'traitMembers' => $traitUsage->facts(),
        ];
    }

    /**
     * Counts PHP inputs that reached structural analysis in the scoring denominator.
     *
     * @param SourceFile $file      - File accepted without fatal parse diagnostics.
     * @param bool       $isBounded - Whether only the text-level checks ran on this file.
     *
     * @return int - 1 when the file enters the scoring denominator, 0 otherwise.
     */
    private static function evaluatedIncrement(SourceFile $file, bool $isBounded): int
    {
        return $file->isPhp() && !$isBounded ? 1 : 0;
    }

    /**
     * Looks up cached findings and returns the key for a later cache write when one can be computed.
     *
     * Disabled caching or unreadable files return no key. Null findings mean a miss, while an empty list is a hit.
     * The budget check runs whenever a key is available, including on cache misses.
     *
     * @param SourceFile $file - Discovered file about to be analysed.
     *
     * @return array{key: string|null, findings: list<Finding>|null, budgetDiagnostic: ParseDiagnostic|null} - State for replay or a later write.
     */
    private function lookUpCachedFile(SourceFile $file): array
    {
        $miss = ['key' => null, 'findings' => null, 'budgetDiagnostic' => null];

        // Unavailable caching or an unreadable input falls through to the source path, which owns diagnostics.
        if (!$this->cache instanceof ResultCache
            || !$this->fingerprint instanceof AnalysisFingerprint
            || !is_readable($file->absolutePath)
        ) {
            return $miss;
        }

        $contents = file_get_contents($file->absolutePath);

        // If a file disappears before it can be read, let source analysis report the failed input.
        if (!is_string($contents)) {
            return $miss;
        }

        // Cache entries hold findings only, so a PHP file with a NUL byte or a gruff directive skips the cache.
        // Parsing it every run keeps the parser's diagnostics for that file in the output.
        if ($file->isPhp() && (str_contains($contents, "\0") || PhpFileParser::mayContainGruffDirective($contents))) {
            return $miss;
        }

        $cacheKey = $this->fingerprint->forFile($file->displayPath, $contents);

        return [
            'key' => $cacheKey,
            'findings' => $this->cache->get($cacheKey),
            'budgetDiagnostic' => PhpFileParser::deepScanBudgetDiagnostic($file, $contents, $this->config->deepScanBudget()),
        ];
    }

    /**
     * Lifts a parse-time diagnostic onto the run, so a bounded or broken file stays visible in the report.
     *
     * @param ParseDiagnostic $diagnostic - Diagnostic raised while parsing, or recomputed from the source on a cache hit.
     * @param SourceFile      $file       - File the diagnostic belongs to; supplies the reported path.
     *
     * @return RunDiagnostic - The same note carrying the file's display path.
     */
    private static function runDiagnosticFor(ParseDiagnostic $diagnostic, SourceFile $file): RunDiagnostic
    {
        return new RunDiagnostic(
            type:     $diagnostic->type,
            message:  $diagnostic->message,
            filePath: $file->displayPath,
            line:     $diagnostic->line,
            isFatal:  $diagnostic->isFatal,
        );
    }
}

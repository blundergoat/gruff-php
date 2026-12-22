<?php

declare(strict_types=1);

namespace GruffPhp\Cli\Command;

use GruffPhp\Engine\Analysis\RunDiagnostic;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Engine\Source\SourceDiscovery;
use GruffPhp\Engine\Source\SourceDiscoveryResult;
use GruffPhp\Rules\RuleRegistry;
use RuntimeException;

/**
 * Collects files and reports missing inputs, invalid report paths and discovery failures.
 * `load()` also parses each discovered file and carries fatal errors and nonfatal notes into the source set.
 * `discover()` leaves parsing to the caller, allowing units to be processed and released one at a time.
 */
final readonly class AnalysisSourceLoader
{
    /**
     * Keeps the rule catalogue that parsing uses to check rule IDs in suppression comments.
     *
     * @param RuleRegistry|null $registry     - Rule IDs for suppression checks. Discovery alone needs no registry.
     * @param list<string>|null $changedFiles - Null allows every eligible source. An empty list selects none.
     */
    public function __construct(private ?RuleRegistry $registry = null, private ?array $changedFiles = null)
    {
    }

    /**
     * Loads discovered files as analysis units, retaining each unit and its diagnostics for batch analysis.
     *
     * @param string $projectRoot - Root used for source discovery and parsing.
     * @param list<string> $paths - Project-relative paths requested by the CLI.
     * @param bool $shouldIncludeIgnored - Whether discovery bypasses optional default and Git ignore filters.
     * @param list<string> $ignoredPathPatterns - Configured patterns excluded even when ignored files are requested.
     * @param array{enabled: bool, maxLines: int, maxBytes: int, override: string}|null $deepScanBudget - Structural-analysis limits.
     *
     * @return AnalysisSourceSet - Discovered files, retained units and diagnostics from discovery and parsing.
     */
    public function load(
        string $projectRoot,
        array  $paths,
        bool   $shouldIncludeIgnored,
        array  $ignoredPathPatterns,
        ?array $deepScanBudget = null,
    ): AnalysisSourceSet {
        ['discovery' => $discoveryResult, 'diagnostics' => $diagnostics] = $this->discover(
            $projectRoot,
            $paths,
            $shouldIncludeIgnored,
            $ignoredPathPatterns,
        );
        $phpFileParser = new PhpFileParser(registry: $this->registry);
        $analysisUnits   = [];


        foreach ($discoveryResult->files as $file) {
            $unit            = $phpFileParser->parse($file, $deepScanBudget);
            $analysisUnits[] = $unit;


            foreach ($unit->diagnostics as $diagnostic) {
                $diagnostics[] = new RunDiagnostic(
                    type:     $diagnostic->type,
                    message:  $diagnostic->message,
                    filePath: $file->displayPath,
                    line:     $diagnostic->line,
                    isFatal:  $diagnostic->isFatal,
                );
            }
        }

        return new AnalysisSourceSet($discoveryResult, $analysisUnits, $diagnostics);
    }

    /**
     * Discovers files and missing paths without parsing, allowing the caller to process units one at a time.
     *
     * @param string $projectRoot - Root used for source discovery.
     * @param list<string> $paths - Project-relative paths requested by the CLI.
     * @param bool $shouldIncludeIgnored - Whether discovery bypasses optional default and Git ignore filters.
     * @param list<string> $ignoredPathPatterns - Configured patterns excluded even when ignored files are requested.
     *
     * @return array{discovery: SourceDiscoveryResult, diagnostics: list<RunDiagnostic>} - Files and discovery diagnostics.
     */
    public function discover(
        string $projectRoot,
        array  $paths,
        bool   $shouldIncludeIgnored,
        array  $ignoredPathPatterns,
    ): array {
        try {
            $discoveryResult = (new SourceDiscovery($projectRoot, $this->changedFiles))->discover($paths, $shouldIncludeIgnored, $ignoredPathPatterns);
        } catch (RuntimeException $error) {
            // If Git cannot start or times out, report the failure instead of scanning files that Git might ignore.
            return [
                'discovery' => new SourceDiscoveryResult([], [], []),
                'diagnostics' => [new RunDiagnostic(type: 'source-discovery', message: $error->getMessage())],
            ];
        }

        return [
            'discovery' => $discoveryResult,
            'diagnostics' => $this->inputDiagnostics($discoveryResult),
        ];
    }

    /**
     * Report missing inputs, names that cannot be represented as portable paths, and links left out of the scan.
     *
     * @param SourceDiscoveryResult $sourceDiscoveryResult - Discovery result with any path error, missing operands and skipped links.
     *
     * @return list<RunDiagnostic> - Report path error first, then missing inputs, then a nonfatal note for each skipped link.
     */
    private function inputDiagnostics(SourceDiscoveryResult $sourceDiscoveryResult): array
    {
        $diagnostics = [];
        if ($sourceDiscoveryResult->pathError !== null) {
            $diagnostics[] = new RunDiagnostic(type: 'report-path', message: $sourceDiscoveryResult->pathError);
        }

        foreach ($sourceDiscoveryResult->missingPaths as $missingPath) {
            $diagnostics[] = new RunDiagnostic(
                type:    'missing-path',
                message: 'Input path does not exist.',
                path:    $missingPath,
            );
        }

        $skipReason = $this->changedFiles === null
            ? 'Skipped a symbolic link that leads outside the project.'
            : 'Skipped a changed symbolic link; its target is checked only if that file is in the project and changed too.';
        foreach ($sourceDiscoveryResult->skippedLinks as $skippedLink) {
            // The other files were still checked, so the note names the link without invalidating the run.
            $diagnostics[] = new RunDiagnostic(
                type:     'skipped-symlink',
                message:  $skipReason,
                filePath: $skippedLink,
                isFatal:  false,
            );
        }

        return $diagnostics;
    }
}

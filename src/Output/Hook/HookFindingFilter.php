<?php

declare(strict_types=1);

namespace GruffPhp\Output\Hook;

use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Results\Diff\DiffFindingFilter;
use GruffPhp\Results\Diff\DiffResult;
use GruffPhp\Results\Finding\Finding;

/**
 * Selects current findings for the JSON returned by `gruff-php hook`.
 *
 * The hook drops matches from the Git comparison, then checks which remaining findings fall inside the requested scope.
 */
final readonly class HookFindingFilter
{
    /**
     * Applies the requested review scope and Git comparison before the hook presents or gates its findings.
     * Counts findings excluded from that view so the caller can account for them.
     *
     * @param list<Finding>       $findings             - Current findings before scope filtering. Empty means the hook has no findings to compare.
     * @param DiffResult|null     $changedRegion        - Changed paths and ranges, or null for a full run.
     * @param array<string, true> $baseStableIdentities - Git comparison identities. Empty means no finding is excluded by the comparison.
     * @param bool                $hasNewOnlySource     - Whether a baseline or Git comparison can classify broad findings.
     * @param list<AnalysisUnit>  $analysisUnits        - Parsed units used to recover declaration spans in symbol scope.
     * @param string              $changedScope         - Requested symbol, hunk, or file scope.
     * @param array<int, array{string, string}> $sizePairs - Current names from HookFindingIdentity::sizePairs(), or empty without a size comparison.
     *
     * @return HookFilterResult - Kept findings, excluded count, and identities for all input findings.
     */
    public function apply(
        array $findings,
        ?DiffResult $changedRegion,
        array $baseStableIdentities,
        bool $hasNewOnlySource,
        array $analysisUnits = [],
        string $changedScope = DiffFindingFilter::SCOPE_SYMBOL,
        array $sizePairs = [],
    ): HookFilterResult {
        $identities                = HookFindingIdentity::forFindings($findings);
        $kept                      = [];
        $findingIdsInChangedRegion = [];
        $changedFileLookup         = [];
        $introducedFiles           = array_fill_keys($changedRegion->introducedFiles ?? [], true);

        // Build a file lookup only when the caller has asked to restrict the hook to a changed region.
        if ($changedRegion instanceof DiffResult && $changedRegion->active) {
            $changedFileLookup = array_fill_keys($changedRegion->changedFiles, true);
            // Symbol and hunk scope need overlap checks. File scope accepts the whole changed file.
            if ($changedScope !== DiffFindingFilter::SCOPE_FILE) {
                $regionMatches = (new DiffFindingFilter())->apply($findings, $changedRegion, $analysisUnits, $changedScope);
                // Remember the exact findings inside the selected region so same-line results stay distinct.
                foreach ($regionMatches->findings as $finding) {
                    $findingIdsInChangedRegion[spl_object_id($finding)] = true;
                }
            }
        }

        // Decide which current findings belong in the hook report after checking scope and comparison history.
        foreach ($findings as $finding) {
            $findingObjectId = spl_object_id($finding);
            $scope           = HookFindingScope::classify($finding);
            $identity        = $identities[$findingObjectId] ?? HookFindingIdentity::forFinding($finding, $scope);
            [$sizeGroup, $sizePair] = $sizePairs[$findingObjectId] ?? ['', ''];
            // The hook's match key includes limitBand and ignores the exact line count.
            // A method that grows into the upper band already survives this filter once, even without --report-size-crossings.
            // That key numbers only the findings. A size comparison uses the method's own position if the earlier version has as many of that name.
            if (isset($baseStableIdentities[$sizeGroup])) {
                $identity = $sizePair;
            }
            if (isset($baseStableIdentities[$identity])) {
                continue;
            }

            // A full scan keeps current findings that were not matched to the comparison.
            if (!$changedRegion instanceof DiffResult || !$changedRegion->active) {
                $kept[] = $finding;
                continue;
            }

            $isChangedFile = isset($changedFileLookup[$finding->filePath]);
            // A path that a piped patch creates had no whole-file finding before, so one needs no earlier version to count as new.
            $canReportFile = $hasNewOnlySource || isset($introducedFiles[$finding->filePath]);
            $isInScope     = match (true) {
                $scope === HookFindingScope::PROJECT => $hasNewOnlySource,
                $changedScope === DiffFindingFilter::SCOPE_FILE => $isChangedFile,
                $scope === HookFindingScope::FILE => $isChangedFile && $canReportFile,
                default => isset($findingIdsInChangedRegion[$findingObjectId]),
            };
            // Publish only findings covered by the requested scope or eligible as new project-wide findings.
            if ($isInScope) {
                $kept[] = $finding;
            }
        }

        return new HookFilterResult($kept, count($findings) - count($kept), $identities);
    }
}

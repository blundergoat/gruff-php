<?php

declare(strict_types=1);

namespace GruffPhp\Output\Reporter;

use GruffPhp\Engine\Analysis\AnalysisReport;
use GruffPhp\Results\Finding\Finding;

/** Shared terminal status and display limits for analysis and summary reports. */
final class TerminalReport
{
    /** Rules whose terminal examples are limited by the family contract. */
    private const CAPPED = [
        'docs.missing-class-phpdoc',
        'docs.missing-constant-phpdoc',
        'docs.missing-file-phpdoc',
        'docs.missing-param-tag',
        'docs.missing-phpdoc',
        'docs.missing-property-phpdoc',
        'docs.missing-return-tag',
        'docs.missing-throws-tag',
    ];

    /**
     * Separate an incomplete scan from an ordinary finding gate.
     *
     * @param AnalysisReport $report - Parsed paths and run diagnostics.
     * @return string - Status and any qualification on the grade.
     */
    public static function status(AnalysisReport $report): string
    {
        $partial = false;
        foreach ($report->diagnostics as $diagnostic) {
            if (!$diagnostic->isFatal) {
                continue;
            }
            if ($diagnostic->type !== 'parse-error' || $report->filesParsed === 0) {
                return 'failed';
            }
            $partial = true;
        }
        if ($partial) {
            return 'partial (grade covers checked files only)';
        }

        return $report->filesParsed === 0 ? 'empty selection' : 'complete';
    }

    /**
     * Describe scan coverage immediately below the finding tally.
     *
     * @param AnalysisReport $report - Results after exclusions and baseline filtering.
     * @return list<string> - Status, coverage, active and reviewed counts.
     */
    public static function coverage(AnalysisReport $report): array
    {
        $status = self::status($report);
        $lines  = ['Status: ' . $status];
        if ($report->diff?->mode === 'stdin' && $report->diff->changedFiles === [] && $status === 'empty selection') {
            $lines[] = 'Empty patch: no files checked.';
        }
        $files = sprintf('Files: %d checked · %d skipped', $report->filesParsed, count($report->ignoredPaths));
        foreach ($report->skipCounts() as $reason => $count) {
            $files .= sprintf(' · %s: %d', $reason, $count);
        }
        $lines[] = $files . ' · list: paths.extensions.php.paths.scanned';
        $hidden  = $report->baseline->suppressedFindings ?? 0;
        $review  = sprintf('Review: %d active · %d baselined', count($report->findings), $hidden);
        $lines[] = $hidden > 0 ? $review . sprintf(' (grade excludes %d baselined findings)', $hidden) : $review;
        if ($report->baseline !== null && !$report->baseline->generated) {
            $lines[] = sprintf('Baseline: %s %s', $report->baseline->source, $report->baseline->path);
        }
        $unassessed = [];
        foreach ($report->score->pillars ?? [] as $pillar) {
            if (!$pillar->applicable || $pillar->grade === null || $status === 'failed') {
                $unassessed[] = $pillar->pillar;
            }
        }
        if ($report->score === null) {
            $lines[] = 'Unassessed: all categories';
        } elseif ($unassessed !== []) {
            $lines[] = 'Unassessed: ' . implode(', ', $unassessed);
        }

        return $lines;
    }

    /**
     * Repeat the affected paths after long reports.
     *
     * @param AnalysisReport $report - Run whose diagnostics determine the retry guidance.
     * @return list<string> - Failure reasons and action, empty on a valid scan.
     */
    public static function footer(AnalysisReport $report): array
    {
        $lines = [];
        foreach ($report->diagnostics as $diagnostic) {
            if ($diagnostic->isFatal) {
                $lines[] = ($diagnostic->filePath ?? $diagnostic->path ?? 'Scan') . ': ' . $diagnostic->message;
            }
        }
        if ($lines !== []) {
            $lines[] = 'Scan incomplete. Fix the reported errors and rerun the same command.';
        }

        return $lines;
    }

    /**
     * Order one terminal row by priority, then severity.
     *
     * @param Finding $finding - Finding to rank.
     * @return array{int, int, int} - Pass, pillar group and severity.
     */
    private static function priority(Finding $finding): array
    {
        $group = match ($finding->pillar->value) {
            'security', 'sensitive-data' => 1,
            'test-quality', 'mutation' => 2,
            'dead-code', 'design', 'complexity', 'size', 'maintainability' => 3,
            'modernisation', 'naming', 'documentation' => 4,
            default => throw new \LogicException('Unranked pillar: ' . $finding->pillar->value),
        };
        $severity = match ($finding->severity->value) {
            'error' => 0, 'warning' => 1, 'advisory' => 2,
        };

        return [$group === 1 ? 0 : ($severity === 0 ? 1 : 2), $group, $severity];
    }

    /**
     * Preserve all findings in the caller's report while limiting the terminal examples.
     *
     * @param list<Finding> $findings - Active findings before the terminal sort.
     * @return array{list<Finding>, array<string, int>} - Visible rows and omitted counts by rule.
     */
    public static function examples(array $findings): array
    {
        usort($findings, static fn(Finding $left, Finding $right): int =>
            (self::priority($left) <=> self::priority($right))
            ?: strcmp($left->filePath, $right->filePath)
            ?: (($left->line ?? 0) <=> ($right->line ?? 0))
            ?: strcmp($left->ruleId, $right->ruleId));
        $shown     = [];
        $omitted   = [];
        $remaining = array_fill_keys(self::CAPPED, 10);
        foreach ($findings as $finding) {
            $id = $finding->ruleId;
            if (isset($remaining[$id]) && $remaining[$id]-- <= 0) {
                $omitted[$id] = ($omitted[$id] ?? 0) + 1;
                continue;
            }
            $shown[] = $finding;
        }
        ksort($omitted);

        return [$shown, $omitted];
    }
}

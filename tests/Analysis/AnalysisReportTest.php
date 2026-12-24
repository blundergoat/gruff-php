<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Analysis;

use GruffPhp\Engine\Analysis\AnalysisReport;
use GruffPhp\Results\Baseline\BaselineReport;
use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use PHPUnit\Framework\TestCase;

/**
 * Checks project-relative paths in machine reports and the per-rule counts and ordering used in summaries.
 */
final class AnalysisReportTest extends TestCase
{
    /**
     * Windows config discovery can supply absolute paths with forward slashes.
     * On POSIX, a space before a slash can be a directory name in a relative path.
     *
     * @return void - Checks that report paths stay relative and exclude external and drive-relative inputs.
     */
    public function testReportPathsRebaseWindowsInputsAndPreserveRelativeNames(): void
    {
        $report = new AnalysisReport(
            toolVersion:     '0.8.0',
            requestedPaths:  ['C:/repo/src/Job.php', 'C:/other/Job.php', 'D:/repo/Job.php', 'C:relative.php', ' /Job.php'],
            format:          'json',
            failOn:          'none',
            filesDiscovered: 1,
            filesParsed:     1,
            ignoredPaths:    [],
            missingPaths:    [],
            diagnostics:     [],
            findings:        [],
            exitCode:        0,
            configPath:      'C:/repo/.gruff-php.yaml',
            baseline:        new BaselineReport('C:/repo/gruff-baseline.json', false, 0, 0, 'full-project'),
            machineContext:  [
                'projectRoot' => 'C:/repo',
                'ignoredPathDetails' => [],
                'shouldIncludeIgnored' => false,
                'unfilteredFindings' => null,
            ],
        );

        $payload = $report->toArray();
        self::assertIsArray($payload['run']);
        self::assertIsArray($payload['baseline']);
        self::assertSame(['src/Job.php', ' /Job.php'], $payload['run']['inputs']);
        self::assertSame('.gruff-php.yaml', $payload['run']['config']);
        self::assertSame('gruff-baseline.json', $payload['baseline']['path']);
    }

    /**
     * Verify findingCountsByRule sums severities per rule and ranks rules by total.
     *
     * @return void - Asserts exact severity buckets and descending totals for three rules.
     */
    public function testFindingCountsByRuleAggregatesAndRanks(): void
    {
        $report = $this->reportFor([
                                       $this->finding('docs.missing-phpdoc', Severity::Advisory),
                                       $this->finding('docs.missing-phpdoc', Severity::Warning),
                                       $this->finding('docs.missing-phpdoc', Severity::Advisory),
                                       $this->finding('size.method-length', Severity::Error),
                                       $this->finding('size.method-length', Severity::Error),
                                       $this->finding('alpha.rule', Severity::Advisory),
                                   ]);

        self::assertSame(
            [
                ['ruleId' => 'docs.missing-phpdoc', 'total' => 3, 'advisory' => 2, 'warning' => 1, 'error' => 0],
                ['ruleId' => 'size.method-length', 'total' => 2, 'advisory' => 0, 'warning' => 0, 'error' => 2],
                ['ruleId' => 'alpha.rule', 'total' => 1, 'advisory' => 1, 'warning' => 0, 'error' => 0],
            ],
            $report->findingCountsByRule(),
        );
    }

    /**
     * Verify ties on total sort by rule id ascending for deterministic output.
     *
     * @return void - Asserts alphabetical rule IDs for equal totals.
     */
    public function testFindingCountsByRuleBreaksTotalTiesByRuleId(): void
    {
        $report = $this->reportFor([
                                       $this->finding('zeta.rule', Severity::Advisory),
                                       $this->finding('alpha.rule', Severity::Advisory),
                                       $this->finding('beta.rule', Severity::Advisory),
                                   ]);

        $ruleIds = array_map(static fn(array $ruleCount): string => $ruleCount['ruleId'], $report->findingCountsByRule());
        self::assertSame(['alpha.rule', 'beta.rule', 'zeta.rule'], $ruleIds);
    }

    /**
     * Build an AnalysisReport from the supplied findings.
     *
     * @param list<Finding> $findings - Findings to expose through the report under test.
     *
     * @return AnalysisReport - report whose findings are the supplied list, with all other fields inert fixtures
     */
    private function reportFor(array $findings): AnalysisReport
    {
        return new AnalysisReport(
            toolVersion:     '0.2.0',
            requestedPaths:  ['src'],
            format:          'text',
            failOn:          'none',
            filesDiscovered: 1,
            filesParsed:     1,
            ignoredPaths:    [],
            missingPaths:    [],
            diagnostics:     [],
            findings:        $findings,
            exitCode:        0,
        );
    }

    /**
     * Build a finding fixture for aggregation tests.
     *
     * @param string   $ruleId - Rule id that drives the grouping/ordering under assertion.
     * @param Severity $severity - Severity the fixture should carry for the case being exercised.
     *
     * @return Finding - finding carrying the given ruleId and severity; all other fields are fixed fixture values
     */
    private function finding(string $ruleId, Severity $severity): Finding
    {
        return new Finding(
            ruleId:     $ruleId,
            message:    'Example finding.',
            filePath:   'src/Example.php',
            line:       1,
            severity:   $severity,
            pillar:     Pillar::Documentation,
            tier:       RuleTier::V01,
            confidence: Confidence::High,
        );
    }
}

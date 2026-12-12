<?php

declare(strict_types=1);

namespace GruffPhp\Rules\TestQuality;

use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use PhpParser\Node\Stmt\ClassMethod;

/**
 * Flags non-Pest test methods whose names split into fewer words than the configured minimum.
 * Uses a configurable minWords threshold as a readability heuristic.
 * Findings are advisory and have low confidence; word count does not establish sentence quality.
 */
final readonly class TestdoxReadabilityRule implements RuleInterface
{
    /**
     * Stable rule identifier for TestDox readability findings.
     */
    public const ID = 'test-quality.testdox-readability';

    /**
     * Describes the testdox-readability rule for the registry and reports.
     *
     * @return RuleDefinition - identity, pillar/tier, advisory severity, and the default minWords=2 threshold; enabled by default
     */
    public function definition(): RuleDefinition
    {
        // Low confidence: a short name is only a hint of poor testdox output, so this stays advisory and on by default.
        return new RuleDefinition(
            id:                 self::ID,
            name:               'Testdox readability',
            pillar:             Pillar::TestQuality,
            tier:               RuleTier::V01,
            defaultSeverity:    Severity::Advisory,
            confidence:         Confidence::Low,
            defaultThresholds:  ['minWords' => 2],
            isEnabledByDefault: true,
            falsePositiveShapes: [
                [
                    'shape'      => 'A short test name that is already precise because its class supplies the subject, such as testInvoke on a single-action class.',
                    'mitigation' => 'Only the method name is tokenised, never the class it sits in, so lengthen the name or raise this rule\'s minWords threshold.',
                ],
            ],
        );
    }

    /**
     * Reports test method names whose word count falls below the readability threshold.
     *
     * @param AnalysisUnit $analysisUnit - Unit whose discovered test methods are checked.
     * @param RuleContext $ruleContext - Supplies the minWords threshold for this analysis pass.
     *
     * @return list<Finding> - One advisory finding per non-Pest test method below minWords; empty when none qualify.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $threshold = (int)$ruleContext->settingsFor($this->definition())->numericThreshold('minWords');
        $findings  = [];


        foreach (TestQualityNodeHelper::testScopes($analysisUnit) as $scope) {

            if ($scope->isPest || !$scope->node instanceof ClassMethod) {
                continue;
            }

            $title = $this->renderTestdox($scope->name);
            $words = preg_split('/\s+/', $title, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $count = count($words);


            if ($count >= $threshold) {
                continue;
            }

            $findings[] = new Finding(
                ruleId:      self::ID,
                message:     sprintf(
                                 '%s would render as testdox "%s" (%d %s), below the %d-word readability threshold.',
                                 $scope->symbol,
                                 $title,
                                 $count,
                                 $count === 1 ? 'word' : 'words',
                                 $threshold,
                             ),
                filePath:    $analysisUnit->file->displayPath,
                line:        $scope->anchorLine(),
                severity:    Severity::Advisory,
                pillar:      Pillar::TestQuality,
                tier:        RuleTier::V01,
                confidence:  Confidence::Low,
                symbol:      $scope->symbol,
                remediation: 'Rename the test so it describes the scenario and expected behaviour (e.g. testProcess -> testProcessRejectsCancelledOrders).',
                metadata:    ['words' => $count, 'threshold' => $threshold],
            );
        }

        return $findings;
    }

    /**
     * Formats a method-name preview using PHPUnit's TestDox casing and word boundaries.
     * The rule counts the words in this title and quotes it in the finding message.
     *
     * @param string $methodName - Test method name as declared; a custom TestDox title on the test is not consulted.
     * @return string - Title with the test prefix removed; empty when nothing follows the prefix.
     */
    private function renderTestdox(string $methodName): string
    {
        $name = ucfirst(preg_replace('/^test_?/', '', $methodName) ?? $methodName);
        // An underscore-separated name already supplies its own word boundaries and case.
        if (str_contains($name, '_')) {
            return trim(str_replace('_', ' ', $name));
        }

        $name = preg_replace_callback('/(?!^)([A-Z])/', static fn(array $matches): string => ' ' . strtolower($matches[1]), $name) ?? $name;

        return trim(preg_replace('/(\d+)/', ' $1', $name) ?? $name);
    }
}

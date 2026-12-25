<?php

declare(strict_types=1);

namespace GruffPhp\Rules\TestQuality;

use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Engine\Project\ComposerRequirements;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use PhpParser\Node\Stmt;

/**
 * Flags a test method that wires its data provider with the legacy `@dataProvider` docblock annotation
 * instead of the modern `#[DataProvider]` attribute, so a reviewer on PHPUnit 10+ can migrate it. Runs
 * over every test method in the file. Advisory, high confidence - the annotation still works on old suites.
 */
final readonly class DataProviderAnnotationRule implements RuleInterface
{
    /**
     * Stable rule identifier for data provider annotation findings.
     */
    public const ID = 'test-quality.data-provider-annotation';

    /**
     * PHPUnit version that introduced the attribute form.
     */
    private const REQUIRED_PHPUNIT = 10.0;

    /**
     * Takes the reader for the project's oldest supported PHPUnit version.
     *
     * @param ComposerRequirements $composerRequirements - Reads composer.json once per project root.
     */
    public function __construct(private ComposerRequirements $composerRequirements = new ComposerRequirements())
    {
    }

    /**
     * Describes the data-provider-annotation rule for the registry and reports.
     *
     * @return RuleDefinition - Rule metadata and defaults.
     */
    public function definition(): RuleDefinition
    {
        // Advisory tier: attribute providers need PHPUnit 10+, so the annotation form stays valid on older suites.
        return new RuleDefinition(
            id:              self::ID,
            name:            'Data provider annotation',
            pillar:          Pillar::TestQuality,
            tier:            RuleTier::V01,
            defaultSeverity: Severity::Advisory,
            confidence:      Confidence::High,
        );
    }

    /**
     * Reports class-method test scopes whose doc comments contain the @dataProvider marker and that have no provider attribute yet.
     * Skips projects whose composer.json still allows a PHPUnit version without attributes.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit to inspect.
     * @param RuleContext  $ruleContext - Supplies the project root that holds composer.json.
     *
     * @return list<Finding> - Findings for class-method doc comments containing the @dataProvider marker.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $oldestPhpUnit = $this->composerRequirements->lowestVersion($ruleContext->projectRoot, 'phpunit/phpunit') ?? self::REQUIRED_PHPUNIT;
        // PHPUnit 9 reads only the annotation, so these projects cannot switch yet.
        if ($oldestPhpUnit < self::REQUIRED_PHPUNIT) {
            return [];
        }

        $findings = [];


        foreach (TestQualityNodeHelper::testScopes($analysisUnit) as $scope) {

            if (!$scope->node instanceof Stmt\ClassMethod) {
                continue;
            }

            $comment = $scope->node->getDocComment()?->getText() ?? '';

            // A test that supports old and new PHPUnit versions carries both forms, so it already follows the advice.
            $hasAttribute = TestQualityNodeHelper::hasAttribute($scope->node, 'DataProvider')
                || TestQualityNodeHelper::hasAttribute($scope->node, 'DataProviderExternal');

            if ($hasAttribute || !str_contains($comment, '@dataProvider')) {
                continue;
            }

            $findings[] = new Finding(
                ruleId:      self::ID,
                message:     sprintf('%s uses @dataProvider instead of the PHPUnit attribute form.', $scope->symbol),
                filePath:    $analysisUnit->file->displayPath,
                line:        $scope->anchorLine(),
                severity:    Severity::Advisory,
                pillar:      Pillar::TestQuality,
                tier:        RuleTier::V01,
                confidence:  Confidence::High,
                symbol:      $scope->symbol,
                remediation: 'Prefer #[DataProvider] for PHPUnit 10+ codebases when the project supports attributes.',
            );
        }

        return $findings;
    }
}

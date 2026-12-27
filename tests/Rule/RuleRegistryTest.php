<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Rule;

use Closure;
use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Config\RuleSelection;
use GruffPhp\Engine\Config\RuleSettings;
use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Rules\Complexity\CognitiveComplexityRule;
use GruffPhp\Rules\Complexity\CyclomaticComplexityRule;
use GruffPhp\Rules\Complexity\HalsteadVolumeRule;
use GruffPhp\Rules\Complexity\MaintainabilityIndexRule;
use GruffPhp\Rules\Complexity\NestingDepthRule;
use GruffPhp\Rules\DeadCode\UnusedPrivateConstantRule;
use GruffPhp\Rules\DeadCode\UnusedPrivateMethodRule;
use GruffPhp\Rules\Modernisation\PublicPropertyRule;
use GruffPhp\Rules\Modernisation\ReadonlyPropertyCandidateRule;
use GruffPhp\Rules\Naming\AbbreviationAllowlistRule;
use GruffPhp\Rules\Naming\IdentifierQualityRule;
use GruffPhp\Rules\Shared\ProjectRuleAccumulator;
use GruffPhp\Rules\Contracts\ProjectRuleInterface;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Rules\Security\DebugModeEnabledRule;
use GruffPhp\Rules\Security\DependencyComposerScriptRule;
use GruffPhp\Rules\Security\DisabledSslVerificationRule;
use GruffPhp\Rules\Security\ErrorSuppressionRule;
use GruffPhp\Rules\Security\ExtractCompactUserInputRule;
use GruffPhp\Rules\Security\HeaderInjectionRule;
use GruffPhp\Rules\Security\PermissiveCorsRule;
use GruffPhp\Rules\Security\RequestControlledUrlRule;
use GruffPhp\Rules\Security\SilentCatchRule;
use GruffPhp\Rules\Security\UnsafeArchiveExtractionRule;
use GruffPhp\Rules\Security\UnsafeXmlLoadingRule;
use GruffPhp\Rules\SensitiveData\ApiKeyPatternRule;
use GruffPhp\Rules\SensitiveData\AwsAccessKeyRule;
use GruffPhp\Rules\SensitiveData\DatabaseUrlPasswordRule;
use GruffPhp\Rules\SensitiveData\GcpServiceAccountKeyRule;
use GruffPhp\Rules\SensitiveData\JwtTokenRule;
use GruffPhp\Rules\SensitiveData\PiiTestFixtureRule;
use GruffPhp\Rules\SensitiveData\PrivateKeyRule;
use GruffPhp\Rules\Size\ClassLengthRule;
use GruffPhp\Rules\Size\FileLengthRule;
use GruffPhp\Rules\Size\MethodLengthRule;
use GruffPhp\Rules\Size\ParameterCountRule;
use GruffPhp\Rules\Size\PropertyCountRule;
use GruffPhp\Rules\Size\PublicMethodCountRule;
use GruffPhp\Rules\TestQuality\DataProviderAnnotationRule;
use GruffPhp\Rules\TestQuality\NoAssertionsRule;
use GruffPhp\Rules\TestQuality\PrivateReflectionRule;
use GruffPhp\Rules\TestQuality\StaticAnalysisRedundantTestRule;
use GruffPhp\Rules\TestQuality\SutNotCalledRule;
use GruffPhp\Rules\TestQuality\TestLongerThanSutRule;
use GruffPhp\Rules\TestQuality\TestNamingConsistencyRule;
use GruffPhp\Rules\TestQuality\TrivialSnapshotRule;
use GruffPhp\Rules\Waste\CommentedOutCodeRule;
use GruffPhp\Rules\Waste\EmptyMethodRule;
use GruffPhp\Rules\Waste\UnreachableCodeRule;
use GruffPhp\Rules\Waste\UnusedImportRule;
use GruffPhp\Engine\Source\SourceFile;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Covers default rule registration, reporting metadata, and configured rule execution.
 * Checks duplicate-ID rejection and deduplication of repeated README-scoped findings.
 * Exercises project accumulation and enabled-rule resolution under different configurations.
 */
final class RuleRegistryTest extends TestCase
{
    /**
     * Ratchet for rules that still let their name stand in for a written description. Lower it whenever
     * the real count drops; never raise it.
     */
    private const MAX_RULES_WITHOUT_DESCRIPTION = 63;

    /**
     * Assert that the default registry recognises every rule ID listed by this test.
     *
     * @return void - Asserts no listed rule ID is missing from the default registry.
     */
    public function testDefaultRegistryContainsStableRuleIds(): void
    {
        $registry        = RuleRegistry::defaults();
        $expectedRuleIds = [
            CognitiveComplexityRule::ID, CyclomaticComplexityRule::ID,
            HalsteadVolumeRule::ID, MaintainabilityIndexRule::ID,
            NestingDepthRule::ID,
            UnusedPrivateConstantRule::ID,
            UnusedPrivateMethodRule::ID,
            CommentedOutCodeRule::ID,
            EmptyMethodRule::ID,
            UnreachableCodeRule::ID, UnusedImportRule::ID,
            AbbreviationAllowlistRule::ID,
            IdentifierQualityRule::ID, PublicPropertyRule::ID,
            ReadonlyPropertyCandidateRule::ID, ApiKeyPatternRule::ID,
            AwsAccessKeyRule::ID, DatabaseUrlPasswordRule::ID,
            GcpServiceAccountKeyRule::ID,
            JwtTokenRule::ID,
            PiiTestFixtureRule::ID, PrivateKeyRule::ID,
            DebugModeEnabledRule::ID,
            DependencyComposerScriptRule::ID,
            DisabledSslVerificationRule::ID,
            ErrorSuppressionRule::ID, ExtractCompactUserInputRule::ID,
            HeaderInjectionRule::ID,
            PermissiveCorsRule::ID,
            RequestControlledUrlRule::ID,
            SilentCatchRule::ID,
            UnsafeArchiveExtractionRule::ID, UnsafeXmlLoadingRule::ID,
            DataProviderAnnotationRule::ID, NoAssertionsRule::ID,
            PrivateReflectionRule::ID,
            StaticAnalysisRedundantTestRule::ID,
            SutNotCalledRule::ID, TestLongerThanSutRule::ID,
            TestNamingConsistencyRule::ID,
            TrivialSnapshotRule::ID,
            ClassLengthRule::ID, FileLengthRule::ID,
            MethodLengthRule::ID, ParameterCountRule::ID,
            PropertyCountRule::ID, PublicMethodCountRule::ID,
        ];
        $missingRuleIds = array_values(array_filter(
                                            $expectedRuleIds,
                                            static fn(string $ruleId): bool => !$registry->has($ruleId),
                                        ));

        self::assertSame([], $missingRuleIds);
    }

    /**
     * Verify that enabled file-length analysis reports the fixture's warning and metadata.
     *
     * @return void - Asserts one file-length warning with the expected pillar and line-count metadata.
     */
    public function testRunsEnabledRulesOverParsedFiles(): void
    {
        $registry = RuleRegistry::defaults();
        $config   = AnalysisConfig::fromRegistry($registry)->withRuleSettings(
            FileLengthRule::ID,
            new RuleSettings(true, ['warning' => 3, 'error' => 999]),
        );

        $allFindings = $registry->analyse(
            [$this->parseFixture('tests/Fixtures/Source/mixed/alpha.php')],
            new RuleContext(__DIR__ . '/../..', $config),
        );

        $findings = array_values(array_filter($allFindings, static fn($finding) => $finding->ruleId === FileLengthRule::ID));

        self::assertCount(1, $findings);
        self::assertSame(FileLengthRule::ID, $findings[0]->ruleId);
        self::assertSame(Severity::Warning, $findings[0]->severity);
        self::assertSame(Pillar::Size, $findings[0]->pillar);
        // 11 substantive lines: the fixture's blank and comment-only lines are free under file-length.
        self::assertSame(['lines' => 11, 'threshold' => 3, 'thresholdType' => 'warning', 'limitBand' => 'upper'], $findings[0]->metadata);
    }

    /**
     * Verify that disabling file-length analysis suppresses its findings.
     *
     * @return void - Asserts that the disabled file-length rule emits no findings for the fixture.
     */
    public function testSkipsDisabledRules(): void
    {
        $registry = RuleRegistry::defaults();
        $config   = AnalysisConfig::fromRegistry($registry)->withRuleSettings(
            FileLengthRule::ID,
            new RuleSettings(false, ['warning' => 3, 'error' => 999]),
        );

        $allFindings = $registry->analyse(
            [$this->parseFixture('tests/Fixtures/Source/mixed/alpha.php')],
            new RuleContext(__DIR__ . '/../..', $config),
        );

        $fileLengthFindings = array_filter($allFindings, static fn($finding) => $finding->ruleId === FileLengthRule::ID);
        self::assertSame([], array_values($fileLengthFindings));
    }

    /**
     * Verify that repeated README-scoped findings from two units collapse to one.
     *
     * @return void - Asserts one remaining finding with the fixture rule ID and README.md path.
     */
    public function testDeduplicatesProjectLevelFindingsAcrossUnits(): void
    {
        $ruleRegistry = new RuleRegistry([$this->duplicateProjectRule()]);
        $config       = AnalysisConfig::fromRegistry($ruleRegistry);

        $findings = $ruleRegistry->analyse(
            [
                $this->parseFixture('tests/Fixtures/Source/mixed/alpha.php'),
                $this->parseFixture('tests/Fixtures/Source/mixed/nested/beta.php'),
            ],
            new RuleContext(__DIR__ . '/../..', $config),
        );

        self::assertCount(1, $findings);
        self::assertSame('test.project-level', $findings[0]->ruleId);
        self::assertSame('README.md', $findings[0]->filePath);
    }

    /**
     * Verify that project accumulation receives both supplied context units.
     *
     * @return void - Asserts project-rule discovery and a finding message containing both fixture paths.
     */
    public function testProjectRuleAccumulatorSeamObservesFullProjectContext(): void
    {
        $ruleRegistry = new RuleRegistry([$this->accumulatingProjectRule()]);
        $config       = AnalysisConfig::fromRegistry($ruleRegistry);
        $alphaUnit    = $this->parseFixture('tests/Fixtures/Source/mixed/alpha.php');
        $betaUnit     = $this->parseFixture('tests/Fixtures/Source/mixed/nested/beta.php');

        self::assertTrue($ruleRegistry->hasEnabledProjectRules($config));
        self::assertSame(['test.accumulating-project-rule'], $ruleRegistry->enabledProjectRuleIds($config));

        $findings = $ruleRegistry->analyse(
            [$alphaUnit],
            new RuleContext(__DIR__ . '/../..', $config),
            [$alphaUnit, $betaUnit],
        );

        self::assertCount(1, $findings);
        self::assertSame('test.accumulating-project-rule', $findings[0]->ruleId);
        self::assertSame(
            'Accumulated: tests/Fixtures/Source/mixed/alpha.php, tests/Fixtures/Source/mixed/nested/beta.php.',
            $findings[0]->message,
        );
    }

    /**
     * Verify that no bundled rule needs all files of a project at once.
     * The summary command gives the rules one file at a time, so it would skip such a rule without a message.
     *
     * @return void - Asserts that a bundled project rule, if there is one, collects what it needs file by file.
     */
    public function testBundledRulesCanRunOnOneFileAtATime(): void
    {
        $needsAllFiles = array_filter(
            RuleRegistry::defaults()->all(),
            static fn(RuleInterface|ProjectRuleInterface $rule): bool => $rule instanceof ProjectRuleInterface && !$rule instanceof ProjectRuleAccumulator,
        );

        self::assertSame([], $needsAllFiles);
    }

    /**
     * Verify that duplicate rule IDs are rejected.
     *
     * @return void - Expects InvalidArgumentException with the duplicate rule ID in its message.
     */
    public function testRejectsDuplicateRuleIds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Duplicate rule id "test.duplicate".');

        new RuleRegistry([
                             $this->fakeRule('test.duplicate'),
                             $this->fakeRule('test.duplicate'),
                         ]);
    }

    /**
     * Verify default rules have listable descriptions.
     *
     * @return void - Asserts that every default rule exposes nonblank display text.
     */
    public function testDefaultRulesHaveListableDescriptions(): void
    {
        $missingDescriptionIds = array_values(array_map(
                                                  static fn($rule): string => $rule->definition()->id,
                                                  array_filter(
                                                      RuleRegistry::defaults()->all(),
                                                      static fn($rule): bool => trim($rule->definition()->description()) === '',
                                                  ),
                                              ));

        self::assertSame([], $missingDescriptionIds);
    }

    /**
     * Verify that blank configured descriptions stay within the fixed ratchet limit.
     *
     * @return void - Asserts at most MAX_RULES_WITHOUT_DESCRIPTION default rules have blank raw descriptions.
     */
    public function testRulesFallingBackToTheirNameDoNotGrow(): void
    {
        // Read the raw property because description() replaces an empty configured description with the rule name.



        $fallbackIds = array_values(array_map(
                                        static fn($rule): string => $rule->definition()->id,
                                        array_filter(
                                            RuleRegistry::defaults()->all(),
                                            static fn($rule): bool => trim($rule->definition()->description) === '',
                                        ),
                                    ));

        self::assertLessThanOrEqual(
            self::MAX_RULES_WITHOUT_DESCRIPTION,
            count($fallbackIds),
            'A rule shipped without a description. Add one, or lower MAX_RULES_WITHOUT_DESCRIPTION when the count drops.',
        );
    }

    /**
     * Verify default rule definitions keep stable reporting and config metadata.
     *
     * @return void - Asserts 79 definitions and the expected hash of their sorted metadata.
     */
    public function testDefaultRuleDefinitionsStayStable(): void
    {
        $definitions = array_map(static function ($rule): array {
            $definition = $rule->definition();

            $single = $definition->severityThreshold;

            // The hash asserts the listable definition surface, not object identity.
            return [
                'id' => $definition->id,
                'name' => $definition->name,
                'description' => $definition->description(),
                'pillar' => $definition->pillar->value,
                'secondaryPillars' => array_map(static fn(Pillar $pillar): string => $pillar->value, $definition->secondaryPillars),
                'tier' => $definition->tier->value,
                'defaultSeverity' => $definition->defaultSeverity->value,
                'confidence' => $definition->confidence->value,
                'defaultThresholds' => $definition->defaultThresholds,
                'defaultSeverityThreshold' => $single === null
                    ? null
                    : ['threshold' => $single->threshold, 'severity' => $single->severity->value],
                'defaultEnabled' => $definition->isEnabledByDefault,
                'defaultOptions' => $definition->defaultOptions,
            ];
        }, RuleRegistry::defaults()->all());

        usort($definitions, static fn(array $left, array $right): int => $left['id'] <=> $right['id']);
        $json = json_encode($definitions, JSON_THROW_ON_ERROR);

        // 0.7.0 deletes security.process-command-construction, security.reflected-xss and security.timing-safe-comparison (84 -> 81),
        // then security.dangerous-function-call, security.sql-concatenation and security.unsafe-unserialize (81 -> 78).
        self::assertCount(79, $definitions);












        // After 0.8.0 docs.missing-phpdoc reports a warning instead of an error (ADR-032).
        self::assertSame(
            'cecfc743aab05e7f197fdb7844486deb9d9387012a27886b5e67f240522bcb8e',
            hash('sha256', $json),
        );
    }

    /**
     * Verify that repeated enabled-rule resolution preserves results without rereading definitions.
     *
     * @return void - Asserts identical rule lists and an unchanged definition-call counter across two resolutions.
     */
    public function testEnabledRulesAreMemoisedPerConfigObject(): void
    {
        $definitionCalls = 0;
        $countingRule    = $this->definitionCountingRule(static function () use (&$definitionCalls): void {
            $definitionCalls++;
        });
        $registry    = new RuleRegistry([$countingRule]);
        $config      = AnalysisConfig::fromRegistry($registry);
        $callsBefore = $definitionCalls;

        $firstResolution  = $registry->enabledRules($config);
        $secondResolution = $registry->enabledRules($config);

        self::assertSame([$countingRule], $firstResolution);
        self::assertSame($firstResolution, $secondResolution);
        self::assertSame(
            $callsBefore,
            $definitionCalls,
            'enabledRules() must not re-invoke definition(); the registry snapshots definitions at construction',
        );
    }

    /**
     * Verify that excluding file-length affects only the narrowed configuration's enabled rules.
     *
     * @return void - Asserts file-length membership differs and resolving the original config preserves its rule list.
     */
    public function testDifferentConfigObjectsResolveDifferentEnabledRuleSets(): void
    {
        $registry       = RuleRegistry::defaults();
        $fullConfig     = AnalysisConfig::fromRegistry($registry);
        $narrowedConfig = $fullConfig->withRuleSelection(new RuleSelection(excludeRules: [FileLengthRule::ID]));

        $fullRules     = $registry->enabledRules($fullConfig);
        $narrowedRules = $registry->enabledRules($narrowedConfig);
        $fullRuleIds   = array_map(static fn($rule): string => $rule->definition()->id, $fullRules);
        $narrowedIds   = array_map(static fn($rule): string => $rule->definition()->id, $narrowedRules);

        self::assertContains(FileLengthRule::ID, $fullRuleIds);
        self::assertNotContains(FileLengthRule::ID, $narrowedIds);
        self::assertSame($fullRules, $registry->enabledRules($fullConfig), 'the narrowed config must not poison the full config cache entry');
    }

    /**
     * Verify class-length ignores docblock padding but still reports a substantive class.
     *
     * @return void - Asserts no finding for docblock padding and one 33-line finding for substantive class code.
     */
    public function testClassLengthCountsSubstantiveLinesOnly(): void
    {
        $docHeavy = "<?php\nfinal class DocHeavy\n{\n    /**\n";
        for ($index = 0; $index < 30; ++$index) {
            $docHeavy .= "     * doc line {$index}\n";
        }
        $docHeavy .= "     */\n    public int \$value = 1;\n}\n";

        $codeHeavy = "<?php\nfinal class CodeHeavy\n{\n";
        for ($index = 0; $index < 30; ++$index) {
            $codeHeavy .= "    public int \$value{$index} = {$index}; // trailing comment\n";
        }
        $codeHeavy .= "}\n";

        $registry = RuleRegistry::defaults();
        $config   = AnalysisConfig::fromRegistry($registry)->withRuleSettings(
            ClassLengthRule::ID,
            new RuleSettings(true, ['warning' => 20, 'error' => 999]),
        );
        $ruleContext = new RuleContext(__DIR__ . '/../..', $config);
        $rule        = new ClassLengthRule();

        // Thirty docblock lines are free, so the doc-heavy class stays far under the 20-line budget.
        $docFindings = $rule->analyse($this->parseInline($docHeavy), $ruleContext);
        self::assertSame([], $docFindings);

        // Thirty property lines are substantive, so the code-heavy class still reports.
        $codeFindings = $rule->analyse($this->parseInline($codeHeavy), $ruleContext);
        self::assertCount(1, $codeFindings);
        self::assertSame(33, $codeFindings[0]->metadata['lines']);
    }

    /**
     * Parses an inline source string through the real parser via a temporary file.
     *
     * @param string $source - PHP source text to parse.
     *
     * @return AnalysisUnit - Parsed unit for direct rule invocation.
     */
    private function parseInline(string $source): AnalysisUnit
    {
        // SourceFile defaults to PHP parsing, so the temporary path needs no .php suffix.
        $path = tempnam(sys_get_temp_dir(), 'gruff-php-inline-');
        self::assertNotFalse($path);

        try {
            self::assertNotFalse(file_put_contents($path, $source));

            return (new PhpFileParser())->parse(new SourceFile($path, 'inline.php'));
        } finally {
            self::assertTrue(unlink($path));
        }
    }

    /**
     * Parse the named fixture into an analysis unit.
     *
     * @param string $displayPath - Repository-relative fixture path, also used in reported findings.
     *
     * @return AnalysisUnit - the parsed fixture ready for rule analysis
     */
    private function parseFixture(string $displayPath): AnalysisUnit
    {
        $absolutePath = __DIR__ . '/../..' . '/' . $displayPath;

        return (new PhpFileParser())->parse(new SourceFile($absolutePath, $displayPath));
    }

    /**
     * Build a fixture rule that reports every definition() invocation through the given callback.
     *
     * @param Closure $onDefinitionCall - Invoked once per definition() call, before the definition is built.
     *
     * @return RuleInterface - an anonymous findings-free rule whose definition() calls are observable
     */
    private function definitionCountingRule(Closure $onDefinitionCall): RuleInterface
    {
        return new readonly class ($onDefinitionCall) implements RuleInterface {
            /**
             * Build the counting fixture rule.
             *
             * @param Closure $onDefinitionCall - Invoked once per definition() call.
             */
            public function __construct(private Closure $onDefinitionCall)
            {
            }

            /**
             * Return metadata for the fixture rule, reporting the invocation first.
             *
             * @return RuleDefinition - the counting fixture's deterministic identity and reporting metadata
             */
            public function definition(): RuleDefinition
            {
                ($this->onDefinitionCall)();

                return new RuleDefinition(
                    id:              'test.definition-counting',
                    name:            'Definition counting fixture',
                    pillar:          Pillar::Maintainability,
                    tier:            RuleTier::V01,
                    defaultSeverity: Severity::Advisory,
                    confidence:      Confidence::Low,
                );
            }

            /**
             * Return findings produced by the fixture rule.
             *
             * @param AnalysisUnit $analysisUnit - Unused; no source inspection occurs.
             * @param RuleContext  $ruleContext  - Unused; configuration does not affect the empty result.
             *
             * @return list<\GruffPhp\Results\Finding\Finding> - always empty; this fixture only observes definition() calls
             */
            public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
            {
                return [];
            }
        };
    }

    /**
     * Build a fixture rule with the requested identifier.
     *
     * @param string $id - Identifier used in metadata and findings; validated when definition() is called.
     *
     * @return RuleInterface - an anonymous rule emitting one finding under the given id
     */
    private function fakeRule(string $id): RuleInterface
    {
        return new readonly class ($id) implements RuleInterface {
            /**
             * Build the anonymous fixture rule.
             *
             * @param string $id - Identifier used in findings and validated when definition() builds its metadata.
             */
            public function __construct(private string $id)
            {
            }

            /**
             * Return metadata for the fixture rule.
             *
             * @return RuleDefinition - the fixture's deterministic identity and reporting metadata
             */
            public function definition(): RuleDefinition
            {
                return new RuleDefinition(
                    id:              $this->id,
                    name:            'Fake rule',
                    pillar:          Pillar::Maintainability,
                    tier:            RuleTier::V01,
                    defaultSeverity: Severity::Advisory,
                    confidence:      Confidence::Low,
                );
            }

            /**
             * Return findings produced by the fixture rule.
             *
             * @param AnalysisUnit $analysisUnit - Supplies the display path attached to the synthetic finding.
             * @param RuleContext  $ruleContext  - Unused; finding metadata is fixed by this fixture.
             *
             * @return list<\GruffPhp\Results\Finding\Finding> - exactly one synthetic finding tagged with this rule's id, per unit
             */
            public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
            {
                return [
                    new Finding(
                        ruleId:     $this->id,
                        message:    'Fake finding.',
                        filePath:   $analysisUnit->file->displayPath,
                        line:       1,
                        severity:   Severity::Advisory,
                        pillar:     Pillar::Maintainability,
                        tier:       RuleTier::V01,
                        confidence: Confidence::Low,
                    ),
                ];
            }
        };
    }

    /**
     * Build a streaming project-rule fixture that records every accumulated unit path.
     *
     * @return ProjectRuleInterface - an anonymous accumulator emitting one finding that lists the unit paths it observed
     */
    private function accumulatingProjectRule(): ProjectRuleInterface
    {
        return new class () implements ProjectRuleInterface, ProjectRuleAccumulator {
            /**
             * Display paths of every unit fed to accumulate(), in arrival order.
             *
             * @var list<string> - Ordered paths, cleared by startProject() before each pass.
             */
            private array $observedPaths = [];

            /**
             * Return metadata for the fixture rule.
             *
             * @return RuleDefinition - the accumulator fixture's deterministic identity and reporting metadata
             */
            public function definition(): RuleDefinition
            {
                return new RuleDefinition(
                    id:              'test.accumulating-project-rule',
                    name:            'Accumulating project rule fixture',
                    pillar:          Pillar::Maintainability,
                    tier:            RuleTier::V01,
                    defaultSeverity: Severity::Advisory,
                    confidence:      Confidence::Low,
                );
            }

            /**
             * Reset the accumulated unit paths for a fresh project pass.
             *
             * @param RuleContext $ruleContext - Unused; reset does not depend on configuration.
             *
             * @return void - Clears all previously recorded paths.
             */
            public function startProject(RuleContext $ruleContext): void
            {
                $this->observedPaths = [];
            }

            /**
             * Record one analysed unit's display path.
             *
             * @param AnalysisUnit $analysisUnit - Supplies the display path appended in arrival order.
             * @param RuleContext  $ruleContext  - Unused; recording does not depend on configuration.
             *
             * @return void - Appends one path, including repeated paths.
             */
            public function accumulate(AnalysisUnit $analysisUnit, RuleContext $ruleContext): void
            {
                $this->observedPaths[] = $analysisUnit->file->displayPath;
            }

            /**
             * Emit one finding listing every accumulated unit path.
             *
             * @param RuleContext $ruleContext - Unused; output depends only on recorded paths.
             *
             * @return list<Finding> - One finding, even with no paths; its file path is 'unknown' when none were recorded.
             */
            public function finishProject(RuleContext $ruleContext): array
            {
                return [
                    new Finding(
                        ruleId:     'test.accumulating-project-rule',
                        message:    sprintf('Accumulated: %s.', implode(', ', $this->observedPaths)),
                        filePath:   $this->observedPaths[0] ?? 'unknown',
                        line:       1,
                        severity:   Severity::Advisory,
                        pillar:     Pillar::Maintainability,
                        tier:       RuleTier::V01,
                        confidence: Confidence::Low,
                    ),
                ];
            }

            /**
             * Run the legacy whole-project pass for the fixture.
             *
             * @param list<AnalysisUnit> $units       - Unused; this entry point always returns an empty list.
             * @param RuleContext        $ruleContext - Unused; this entry point performs no analysis.
             *
             * @return list<Finding> - always empty; the registry routes this accumulator through the streaming seam instead
             */
            public function analyseProject(array $units, RuleContext $ruleContext): array
            {
                return [];
            }
        };
    }

    /**
     * Build a per-unit fixture that repeats the same README-scoped finding.
     *
     * @return RuleInterface - A rule emitting identical findings across units for the deduplication test.
     */
    private function duplicateProjectRule(): RuleInterface
    {
        return new readonly class () implements RuleInterface {
            /**
             * Return metadata for the fixture rule.
             *
             * @return RuleDefinition - Fixed identity and reporting metadata for the repeated README-scoped finding.
             */
            public function definition(): RuleDefinition
            {
                return new RuleDefinition(
                    id:              'test.project-level',
                    name:            'Project-level fixture',
                    pillar:          Pillar::Documentation,
                    tier:            RuleTier::V01,
                    defaultSeverity: Severity::Warning,
                    confidence:      Confidence::High,
                );
            }

            /**
             * Return findings produced by the fixture rule.
             *
             * @param AnalysisUnit $analysisUnit - Unused; each call targets README.md.
             * @param RuleContext  $ruleContext  - Unused; findings have fixed metadata.
             *
             * @return list<\GruffPhp\Results\Finding\Finding> - one README-scoped finding per unit, so dedup must collapse them to one
             */
            public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
            {
                return [
                    new Finding(
                        ruleId:     'test.project-level',
                        message:    'Project has no README.md.',
                        filePath:   'README.md',
                        line:       null,
                        severity:   Severity::Warning,
                        pillar:     Pillar::Documentation,
                        tier:       RuleTier::V01,
                        confidence: Confidence::High,
                    ),
                ];
            }
        };
    }
}

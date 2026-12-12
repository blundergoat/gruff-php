<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Reporting;

use GruffPhp\Engine\Analysis\AnalysisReport;
use GruffPhp\Results\Diff\DiffResult;
use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\BaselineIdentity;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RemediationAction;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Results\Mutation\InfectionMutant;
use GruffPhp\Results\Mutation\InfectionReport;
use GruffPhp\Results\Mutation\MutationAnalysisResult;
use GruffPhp\Results\Mutation\MutationFindingFactory;
use GruffPhp\Output\Reporter\JsonReporter;
use GruffPhp\Output\Reporter\SarifReporter;
use GruffPhp\Results\Scoring\ScoreCalculator;
use GruffPhp\Results\Scoring\ScoreReport;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests SARIF rule metadata, finding locations, severity levels, and baseline fingerprints.
 * Compares schema identifiers and finding rule IDs with native JSON output.
 * Uses decoded payload assertions to inspect populated and unscored reports.
 *
 * @phpstan-type JsonScalar bool|float|int|object|string|null
 * @phpstan-type JsonLevel8 array<array-key, JsonScalar>
 * @phpstan-type JsonLevel7 array<array-key, JsonScalar|JsonLevel8>
 * @phpstan-type JsonLevel6 array<array-key, JsonScalar|JsonLevel7>
 * @phpstan-type JsonLevel5 array<array-key, JsonScalar|JsonLevel6>
 * @phpstan-type JsonLevel4 array<array-key, JsonScalar|JsonLevel5>
 * @phpstan-type JsonLevel3 array<array-key, JsonScalar|JsonLevel4>
 * @phpstan-type JsonLevel2 array<array-key, JsonScalar|JsonLevel3>
 * @phpstan-type JsonLevel1 array<array-key, JsonScalar|JsonLevel2>
 * @phpstan-type JsonArray array<array-key, JsonScalar|JsonLevel1>
 * @phpstan-type JsonValue JsonScalar|JsonLevel1|JsonLevel2|JsonLevel3|JsonLevel4|JsonLevel5|JsonLevel6|JsonLevel7|JsonLevel8|JsonArray
 */
final class SarifReporterTest extends TestCase
{
    /**
     * Verify SARIF output preserves native report identity while exposing code-scanning metadata.
     *
     * @return void - Asserts registry metadata, result identity and location, and run properties.
     * @throws JsonException - If decoding the rendered SARIF or native JSON fails.
     */
    public function testSarifReporterEmitsRegistryRulesResultIdentityAndRunProperties(): void
    {
        $finding = $this->findingWithRemediationMetadata();
        $findings = [$finding];
        $score    = (new ScoreCalculator())->calculate($findings, 10, null, DiffResult::inactive());
        $report   = $this->report($findings, $score);

        $payload  = $this->decode((new SarifReporter())->render($report));
        $sarifRun = $this->stringKeyedArray($this->listValue($payload, 'runs')[0] ?? null);
        $driver   = $this->stringKeyedArray($this->stringKeyedArray($this->stringKeyedArray($sarifRun, 'tool'), 'driver'));
        $rules    = $this->listValue($driver, 'rules');
        $ruleIds  = array_map(
            fn(mixed $rule): string => $this->stringValue($this->stringKeyedArray($rule), 'id'),
            $rules,
        );
        $sortedRuleIds = $ruleIds;
        sort($sortedRuleIds, SORT_STRING);
        $result    = $this->stringKeyedArray($this->listValue($sarifRun, 'results')[0] ?? null);
        $ruleIndex = $result['ruleIndex'] ?? null;
        self::assertIsInt($ruleIndex);
        $matchingRule = $this->stringKeyedArray($rules[$ruleIndex] ?? null);

        self::assertSame('2.1.0', $this->stringValue($payload, 'version'));
        self::assertSame('gruff-php', $this->stringValue($driver, 'name'));
        self::assertSame('0.1.0-test', $this->stringValue($driver, 'semanticVersion'));
        self::assertArrayNotHasKey('informationUri', $driver);
        self::assertSame($sortedRuleIds, $ruleIds);
        self::assertContains('size.file-length', $ruleIds);
        self::assertSame('security.error-suppression', $this->stringValue($result, 'ruleId'));
        self::assertSame('security.error-suppression', $this->stringValue($matchingRule, 'id'));
        self::assertSame('Error suppression operator', $this->stringValue($matchingRule, 'name'));
        self::assertSame('warning', $this->stringValue($this->stringKeyedArray($matchingRule, 'properties'), 'defaultSeverity'));
        self::assertSame('error', $this->stringValue($result, 'level'));
        self::assertSame('Error suppression hides a failing fopen().', $this->stringValue($this->stringKeyedArray($result, 'message'), 'text'));
        self::assertSame('src/app.php', $this->stringValue(
            $this->stringKeyedArray(
                $this->stringKeyedArray(
                    $this->stringKeyedArray($this->listValue($result, 'locations')[0] ?? null),
                    'physicalLocation',
                ),
                'artifactLocation',
            ),
            'uri',
        ));
        $region = $this->stringKeyedArray(
            $this->stringKeyedArray($this->listValue($result, 'locations')[0] ?? null),
            'physicalLocation',
        )['region'];
        self::assertIsArray($region);
        $expectedStartLine   = $finding->line;
        $expectedStartColumn = $finding->column;
        $expectedEndLine     = $finding->endLine;
        self::assertSame($expectedStartLine, $region['startLine'] ?? null);
        self::assertSame($expectedStartColumn, $region['startColumn'] ?? null);
        self::assertSame($expectedEndLine, $region['endLine'] ?? null);
        $partialFingerprints = $this->stringKeyedArray($result, 'partialFingerprints');
        // Code scanning groups alerts by the stable finding identity also used for baseline matching.
        self::assertSame(
            BaselineIdentity::identityOf($finding, 1),
            $this->stringValue($partialFingerprints, 'gruffFingerprint'),
        );
        self::assertArrayNotHasKey('primary', $partialFingerprints);
        $resultProperties = $this->stringKeyedArray($result, 'properties');
        self::assertSame(['maintainability'], $this->listValue($resultProperties, 'secondaryPillars'));
        $resultMetadata = $this->stringKeyedArray($resultProperties, 'metadata');
        self::assertSame('fopen', $resultMetadata['target'] ?? null);
        self::assertSame('CONSIDER', $resultMetadata['remediationAction'] ?? null);
        self::assertSame('allowlists.acceptedAbbreviations', $resultMetadata['configurationKey'] ?? null);
        $this->assertRunScoreAndJsonMetadata($sarifRun, $score, $report);
        self::assertArrayNotHasKey('codeFlows', $result);
        self::assertArrayNotHasKey('threadFlows', $result);
        self::assertArrayNotHasKey('fixes', $result);
    }

    /**
     * Builds the fopen() error-suppression finding with a CONSIDER remediation that points at allowlists.acceptedAbbreviations, plus a full source span.
     *
     * @return Finding - Finding shared by the SARIF and JSON checks.
     */
    private function findingWithRemediationMetadata(): Finding
    {
        return new Finding(
            ruleId:           'security.error-suppression',
            message:          'Error suppression hides a failing fopen().',
            filePath:         './src\\app.php',
            line:             12,
            severity:         Severity::Error,
            pillar:           Pillar::Security,
            tier:             RuleTier::V01,
            confidence:       Confidence::High,
            endLine:          13,
            column:           5,
            symbol:           'run',
            remediation:      'Handle the fopen() failure.',
            secondaryPillars: [Pillar::Maintainability],
            metadata:         array_merge(
                ['target' => 'fopen'],
                RemediationAction::Consider->metadata('allowlists.acceptedAbbreviations'),
            ),
        );
    }

    /**
     * Checks the SARIF run's schema version, score and grade, then the same finding's remediation metadata in JSON output.
     *
     * @param array<array-key, mixed> $sarifRun - Rendered SARIF run.
     * @param ScoreReport $score - Expected score and grade.
     * @param AnalysisReport $report - Original report for JSON rendering.
     * @return void - Asserts the SARIF run properties and the JSON finding metadata.
     */
    private function assertRunScoreAndJsonMetadata(array $sarifRun, ScoreReport $score, AnalysisReport $report): void
    {
        $runProperties = $this->stringKeyedArray($sarifRun, 'properties');
        self::assertSame('gruff.analysis.v3', $this->stringValue($runProperties, 'gruffSchemaVersion'));
        self::assertNotNull($score->composite, 'the fixture evaluated files, so it must carry a composite');
        self::assertSame($score->composite->score, $runProperties['score'] ?? null);
        self::assertSame($score->composite->letter, $runProperties['grade'] ?? null);
        $jsonPayload = $this->decode((new JsonReporter())->render($report));
        self::assertSame('gruff.analysis.v3', $this->stringValue($jsonPayload, 'schemaVersion'));
        $jsonFinding  = $this->stringKeyedArray($this->listValue($jsonPayload, 'findings')[0] ?? null);
        $jsonMetadata = $this->stringKeyedArray($jsonFinding, 'metadata');
        self::assertSame('CONSIDER', $jsonMetadata['remediationAction'] ?? null);
        self::assertSame('allowlists.acceptedAbbreviations', $jsonMetadata['configurationKey'] ?? null);
    }

    /**
     * Verify an empty report has no results, retains registry rules, and omits score and grade properties.
     *
     * @return void - Asserts empty results, a registry rule, the schema identifier, and absent score fields.
     * @throws JsonException - If decoding the rendered SARIF fails.
     */
    public function testSarifReporterHandlesEmptyReportAndOmittedScore(): void
    {
        $payload  = $this->decode((new SarifReporter())->render($this->report([])));
        $sarifRun = $this->stringKeyedArray($this->listValue($payload, 'runs')[0] ?? null);
        $driver   = $this->stringKeyedArray($this->stringKeyedArray($this->stringKeyedArray($sarifRun, 'tool'), 'driver'));

        self::assertSame([], $this->listValue($sarifRun, 'results'));
        self::assertContains('size.file-length', array_map(
            fn(mixed $rule): string => $this->stringValue($this->stringKeyedArray($rule), 'id'),
            $this->listValue($driver, 'rules'),
        ));
        $runProperties = $this->stringKeyedArray($sarifRun, 'properties');
        self::assertSame('gruff.analysis.v3', $this->stringValue($runProperties, 'gruffSchemaVersion'));
        self::assertArrayNotHasKey('score', $runProperties);
        self::assertArrayNotHasKey('grade', $runProperties);
    }

    /**
     * Verify severity values map to SARIF result levels.
     *
     * @param Severity $severity - Finding severity to render.
     * @param string   $level    - Expected SARIF level.
     *
     * @return void - Asserts the rendered result level matches the supplied severity case.
     * @throws JsonException - If decoding the rendered SARIF fails.
     */
    #[DataProvider('severityLevels')]
    public function testSarifReporterMapsSeverityLevels(Severity $severity, string $level): void
    {
        $payload = $this->decode((new SarifReporter())->render($this->report([
                                                                                 $this->finding(severity: $severity),
                                                                             ])));
        $result = $this->stringKeyedArray($this->listValue($this->sarifRun($payload), 'results')[0] ?? null);

        self::assertSame($level, $this->stringValue($result, 'level'));
    }

    /**
     * Provide SARIF severity examples for reporter tests.
     *
     * @return iterable<string, array{0: Severity, 1: string}> - Named pairs of finding severity and expected SARIF level.
     */
    public static function severityLevels(): iterable
    {
        yield 'error' => [Severity::Error, 'error'];
        yield 'warning' => [Severity::Warning, 'warning'];
        yield 'advisory' => [Severity::Advisory, 'note'];
    }

    /**
     * Verify symbol-less findings at different lines receive the same SARIF fingerprint.
     *
     * @return void - Asserts equal fingerprints for the two line values.
     * @throws JsonException - If decoding the rendered SARIF fails.
     */
    public function testSarifFingerprintSurvivesALineShift(): void
    {
        $lineBeforeShift = 10;
        $lineAfterShift  = 20;
        $payload         = $this->decode((new SarifReporter())->render($this->report([
                                                                                         $this->finding(line: $lineBeforeShift),
                                                                                         $this->finding(line: $lineAfterShift),
                                                                                     ])));
        $results = $this->listValue($this->sarifRun($payload), 'results');
        $first   = $this->stringKeyedArray($this->stringKeyedArray($results[0] ?? null), 'partialFingerprints');
        $second  = $this->stringKeyedArray($this->stringKeyedArray($results[1] ?? null), 'partialFingerprints');

        self::assertSame(
            $this->stringValue($first, 'gruffFingerprint'),
            $this->stringValue($second, 'gruffFingerprint'),
        );
    }

    /**
     * Verify separate occurrences of the same variable use the baseline's report-wide ordinal assignments.
     * Their fingerprints must differ so the occurrences retain distinct identities.
     *
     * @return void - Asserts each fingerprint matches its assigned ordinal and the fingerprints differ.
     * @throws JsonException - If decoding the rendered SARIF fails.
     */
    public function testSarifRanksVariableSymbolsAcrossTheReport(): void
    {
        $first   = $this->variableFinding(line: 10);
        $second  = $this->variableFinding(line: 20);
        $payload = $this->decode((new SarifReporter())->render($this->report([$first, $second])));
        $results = $this->listValue($this->sarifRun($payload), 'results');
        $ranked  = BaselineIdentity::assignOrdinals([$first, $second]);

        $firstPrint  = $this->stringValue($this->stringKeyedArray($this->stringKeyedArray($results[0] ?? null), 'partialFingerprints'), 'gruffFingerprint');
        $secondPrint = $this->stringValue($this->stringKeyedArray($this->stringKeyedArray($results[1] ?? null), 'partialFingerprints'), 'gruffFingerprint');

        self::assertSame(BaselineIdentity::identityOf($first, $ranked[spl_object_id($first)]), $firstPrint);
        self::assertSame(BaselineIdentity::identityOf($second, $ranked[spl_object_id($second)]), $secondPrint);
        self::assertNotSame($firstPrint, $secondPrint);
    }

    /**
     * Verify a lone finding on the later @var occurrence receives ordinal 2 from the scanned source.
     *
     * @return void - Asserts the fingerprint matches the later occurrence's baseline identity with ordinal 2.
     * @throws JsonException - If decoding the rendered SARIF fails.
     */
    public function testSarifRanksAVariableAgainstTheScannedSource(): void
    {
        $root = sys_get_temp_dir() . '/gruff-sarif-' . bin2hex(random_bytes(4));
        self::assertTrue(mkdir($root . '/src', 0777, true));
        file_put_contents($root . '/src/app.php', "<?php\n/** @var int \$value the caller checked it */\n\$value = 1;\n/** @var int \$value */\n\$value = 2;\n");

        try {
            $later   = $this->variableFinding(line: 4);
            $payload = $this->decode((new SarifReporter($root))->render($this->report([$later])));
            $results = $this->listValue($this->sarifRun($payload), 'results');
            $print   = $this->stringValue($this->stringKeyedArray($this->stringKeyedArray($results[0] ?? null), 'partialFingerprints'), 'gruffFingerprint');

            self::assertSame(BaselineIdentity::identityOf($later, 2), $print);
        } finally {
            unlink($root . '/src/app.php');
            rmdir($root . '/src');
            rmdir($root);
        }
    }

    /**
     * Build an advisory documentation finding for an occurrence of the variable $value.
     *
     * @param int $line - Line of the occurrence used when assigning declaration ordinals.
     *
     * @return Finding - A documentation finding on $value.
     */
    private function variableFinding(int $line): Finding
    {
        return new Finding(
            ruleId:     'docs.var-annotation-description',
            message:    'Finding message.',
            filePath:   'src/app.php',
            line:       $line,
            severity:   Severity::Advisory,
            pillar:     Pillar::Documentation,
            tier:       RuleTier::V01,
            confidence: Confidence::High,
            symbol:     '$value',
        );
    }

    /**
     * Verify the sensitive-data finding has no partialFingerprints property in its SARIF result.
     *
     * @return void - Asserts the partialFingerprints property is absent.
     * @throws JsonException - If decoding the rendered SARIF fails.
     */
    public function testSarifPublishesNoFingerprintForASensitiveFinding(): void
    {
        $secret  = new Finding(
            ruleId:     'sensitive-data.aws-access-key',
            message:    'Possible AWS access key.',
            filePath:   'src/app.php',
            line:       3,
            severity:   Severity::Error,
            pillar:     Pillar::SensitiveData,
            tier:       RuleTier::V01,
            confidence: Confidence::High,
        );
        $payload = $this->decode((new SarifReporter())->render($this->report([$secret])));
        $result  = $this->stringKeyedArray($this->listValue($this->sarifRun($payload), 'results')[0] ?? null);

        self::assertArrayNotHasKey('partialFingerprints', $result);
    }

    /**
     * Verify the escaped-mutant finding receives a fallback driver rule linked from its SARIF result.
     *
     * @return void - Asserts the fallback rule fields and mutation result metadata.
     * @throws JsonException - If decoding the rendered SARIF fails.
     */
    public function testSarifReporterEmitsFallbackRuleForMutationFinding(): void
    {
        $mutationAnalysisResult = new MutationAnalysisResult(new InfectionReport(
                                                                 reportPath: 'infection.json',
                                                                 stats:      [
                                                                                 'totalMutantsCount' => 1,
                                                                                 'msi' => 0.0,
                                                                                 'coveredCodeMsi' => 0.0,
                                                                                 'mutationCodeCoverage' => 100.0,
                                                                             ],
                                                                 mutants:    [
                                                                                 new InfectionMutant(
                                                                                     status:        'escaped',
                                                                                     filePath:      './tests\\ExampleTest.php',
                                                                                     line:          22,
                                                                                     mutator:       'PublicVisibility',
                                                                                     diff:          'diff',
                                                                                     processOutput: 'output',
                                                                                 ),
                                                                             ],
                                                             ));
        $finding   = (new MutationFindingFactory())->findingsFor($mutationAnalysisResult)[0];
        $payload   = $this->decode((new SarifReporter())->render($this->report([$finding])));
        $sarifRun  = $this->sarifRun($payload);
        $driver    = $this->stringKeyedArray($this->stringKeyedArray($this->stringKeyedArray($sarifRun, 'tool'), 'driver'));
        $rules     = $this->listValue($driver, 'rules');
        $result    = $this->stringKeyedArray($this->listValue($sarifRun, 'results')[0] ?? null);
        $ruleIndex = $result['ruleIndex'] ?? null;
        self::assertIsInt($ruleIndex);
        $matchingRule = $this->stringKeyedArray($rules[$ruleIndex] ?? null);

        self::assertSame('mutation.survived-mutant', $this->stringValue($result, 'ruleId'));
        self::assertSame('mutation.survived-mutant', $this->stringValue($matchingRule, 'id'));
        self::assertSame('mutation.survived-mutant', $this->stringValue($matchingRule, 'name'));
        self::assertSame('mutation.survived-mutant', $this->stringValue($this->stringKeyedArray($matchingRule, 'shortDescription'), 'text'));
        $ruleProperties = $this->stringKeyedArray($matchingRule, 'properties');
        self::assertSame('mutation', $this->stringValue($ruleProperties, 'pillar'));
        self::assertSame('warning', $this->stringValue($ruleProperties, 'severity'));
        $resultProperties = $this->stringKeyedArray($result, 'properties');
        self::assertSame('PublicVisibility', $this->stringValue($resultProperties, 'symbol'));
        self::assertSame('escaped', $this->stringKeyedArray($resultProperties, 'metadata')['status'] ?? null);
    }

    /**
     * Verify optional regions and additional path shapes render without fabricated data.
     *
     * @return void - Asserts normalized path strings, an omitted region, and the supplied start line.
     * @throws JsonException - If decoding the rendered SARIF fails.
     */
    public function testSarifReporterHandlesOptionalRegionsAndAdditionalPathShapes(): void
    {
        $payload = $this->decode((new SarifReporter())->render($this->report([
                                                                                 $this->finding(ruleId: 'fixture.no-line', filePath: 'src\\NoLine.php', line: null),
                                                                                 $this->finding(ruleId: 'fixture.nested-dot', filePath: '././src/NestedDot.php', line: 4),
                                                                                 $this->finding(ruleId: 'fixture.windows-mixed', filePath: 'C:\\repo/src\\Mixed.php', line: 8),
                                                                             ])));
        $results = $this->listValue($this->sarifRun($payload), 'results');

        $firstLocation = $this->physicalLocation($results[0] ?? null);
        self::assertSame('src/NoLine.php', $this->stringValue($this->stringKeyedArray($firstLocation, 'artifactLocation'), 'uri'));
        self::assertArrayNotHasKey('region', $firstLocation);

        $secondLocation = $this->physicalLocation($results[1] ?? null);
        $nestedDotLine  = 4;
        self::assertSame('src/NestedDot.php', $this->stringValue($this->stringKeyedArray($secondLocation, 'artifactLocation'), 'uri'));
        self::assertSame($nestedDotLine, $this->stringKeyedArray($secondLocation, 'region')['startLine'] ?? null);

        $thirdLocation = $this->physicalLocation($results[2] ?? null);
        self::assertSame('C:/repo/src/Mixed.php', $this->stringValue($this->stringKeyedArray($thirdLocation, 'artifactLocation'), 'uri'));
    }

    /**
     * Verify SARIF and native JSON share the schema identifier, finding count, and ordered rule IDs.
     *
     * @return void - Asserts matching schema identifiers, result counts, and rule-ID sequences.
     * @throws JsonException - If decoding either rendered document fails.
     */
    public function testSarifReporterPreservesNativeJsonSchemaAndFindingCount(): void
    {
        $report = $this->report([
                                      $this->finding(ruleId: 'fixture.warning', severity: Severity::Warning),
                                      $this->finding(ruleId: 'fixture.advisory', severity: Severity::Advisory),
                                  ]);
        $json     = $this->decode((new JsonReporter())->render($report));
        $sarif    = $this->decode((new SarifReporter())->render($report));
        $sarifRun = $this->sarifRun($sarif);

        self::assertSame('gruff.analysis.v3', $this->stringValue($json, 'schemaVersion'));
        self::assertSame($this->stringValue($json, 'schemaVersion'), $this->stringValue($this->stringKeyedArray($sarifRun, 'properties'), 'gruffSchemaVersion'));
        self::assertCount(count($this->listValue($json, 'findings')), $this->listValue($sarifRun, 'results'));
        self::assertSame(
            array_map(
                fn(mixed $finding): string => $this->stringValue($this->stringKeyedArray($finding), 'ruleId'),
                $this->listValue($json, 'findings'),
            ),
            array_map(
                fn(mixed $result): string => $this->stringValue($this->stringKeyedArray($result), 'ruleId'),
                $this->listValue($sarifRun, 'results'),
            ),
        );
    }

    /**
     * Build an unscored or explicitly scored SARIF report fixture for renderer assertions.
     *
     * @param list<Finding>    $findings - Findings to attach to the report.
     * @param ScoreReport|null $score    - Precomputed score, or null to let assertions exercise an unscored report.
     *
     * @return AnalysisReport - a sarif-format report carrying only the given findings and optional score, so a test renders a known input
     */
    private function report(array $findings, ?ScoreReport $score = null): AnalysisReport
    {
        return new AnalysisReport(
            toolVersion:     '0.1.0-test',
            requestedPaths:  ['src'],
            format:          'sarif',
            failOn:          'none',
            filesDiscovered: count($findings),
            filesParsed:     count($findings),
            ignoredPaths:    [],
            missingPaths:    [],
            diagnostics:     [],
            findings:        $findings,
            exitCode:        0,
            score:           $score,
            diff:            DiffResult::inactive(),
        );
    }

    /**
     * Build a focused finding for SARIF renderer tests.
     *
     * @param string   $ruleId   - Emitted as the SARIF ruleId; defaulted so tests override only what they assert.
     * @param string   $filePath - Artifact path to render; may contain backslashes, leading ./ segments, or a Windows drive.
     * @param int|null $line     - One-based location line; null exercises rendering when a finding has no line.
     * @param Severity $severity - Drives the mapped SARIF result level; varied to check the severity-to-level mapping.
     *
     * @return Finding - a single finding built from the given fields, ready to render through the SARIF reporter and assert against
     */
    private function finding(
        string   $ruleId = 'security.error-suppression',
        string   $filePath = 'src/app.php',
        ?int     $line = 1,
        Severity $severity = Severity::Warning,
    ): Finding {
        return new Finding(
            ruleId:     $ruleId,
            message:    'Finding message.',
            filePath:   $filePath,
            line:       $line,
            severity:   $severity,
            pillar:     Pillar::Security,
            tier:       RuleTier::V01,
            confidence: Confidence::High,
        );
    }

    /**
     * Extract the first run from a decoded SARIF payload, failing if it is missing or not an array.
     *
     * @param JsonArray $payload - Decoded document whose runs field must contain at least one array-valued entry.
     *
     * @return JsonArray - The first run's array payload; additional runs are ignored.
     */
    private function sarifRun(array $payload): array
    {
        return $this->stringKeyedArray($this->listValue($payload, 'runs')[0] ?? null);
    }

    /**
     * Extract the physicalLocation array from the first location in a SARIF result.
     *
     * @param mixed $result - Decoded result whose locations field must begin with an entry containing a physicalLocation array.
     *
     * @return JsonArray - The first location's physicalLocation array; missing or non-array nodes fail the test.
     */
    private function physicalLocation(mixed $result): array
    {
        // A SARIF result can carry several locations; the reporter only ever emits one, so the source pointer
        // tests assert against (artifact URI plus region) always lives under the first entry.
        return $this->stringKeyedArray(
            $this->stringKeyedArray($this->listValue($this->stringKeyedArray($result), 'locations')[0] ?? null),
            'physicalLocation',
        );
    }

    /**
     * Decode a rendered report and assert that the decoded value is an array.
     *
     * @param string $json - Rendered SARIF or native JSON document to decode.
     *
     * @return JsonArray - The decoded array with its original keys; non-array top-level values fail the test.
     * @throws JsonException - If JSON decoding fails.
     */
    private function decode(string $json): array
    {
        $decodedJson = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $this->stringKeyedArray($decodedJson);
    }

    /**
     * Read an array-valued field and reindex it for positional assertions.
     *
     * @param JsonArray $payload - Decoded payload containing the requested field.
     * @param string    $key     - Key whose value must itself be an array; the test fails if it is absent or scalar.
     *
     * @return list<JsonValue> - the child array re-indexed as a 0-based list so positional access ignores the original keys
     */
    private function listValue(array $payload, string $key): array
    {
        $payloadValue = $payload[$key] ?? null;
        self::assertIsArray($payloadValue);

        return array_values($payloadValue);
    }

    /**
     * Validate and return a decoded array, optionally selecting a child by key.
     *
     * @param mixed       $payload - Decoded JSON node; mixed because it comes from json_decode, and non-arrays fail.
     * @param string|null $key     - When set, descend into that child first; null treats $payload itself as the target.
     *
     * @return JsonArray - The validated array with its keys preserved, including empty arrays and integer-keyed lists.
     */
    private function stringKeyedArray(mixed $payload, ?string $key = null): array
    {
        $payloadValue = $key === null && is_array($payload) ? $payload : (is_array($payload) ? ($payload[$key] ?? null) : null);
        $this->assertJsonArray($payloadValue);
        // The assertJsonArray() annotation narrows $payloadValue to JsonArray after recursive validation.

        return $payloadValue;
    }

    /**
     * Assert that a value is an array whose nested leaves match the JsonScalar alias.
     * Keys are not constrained, and nested arrays may be empty.
     *
     * @param mixed $payload - Array to validate recursively; empty arrays and object leaves are accepted.
     *
     * @phpstan-assert JsonArray $payload
     *
     * @return void - Asserts nested arrays contain only null, scalar, or object leaves.
     */
    private function assertJsonArray(mixed $payload): void
    {
        self::assertIsArray($payload);

        foreach ($payload as $payloadValue) {
            if (is_array($payloadValue)) {
                $this->assertJsonArray($payloadValue);

                continue;
            }

            self::assertTrue(
                $payloadValue === null
                || is_bool($payloadValue)
                || is_float($payloadValue)
                || is_int($payloadValue)
                || is_object($payloadValue)
                || is_string($payloadValue),
            );
        }
    }

    /**
     * Read a string-valued field, failing the test if the field is missing or has another type.
     *
     * @param JsonArray $payload - Decoded payload containing the requested field.
     * @param string    $key     - Key whose value must be a string; the test fails if it is missing or non-string.
     *
     * @return string - The value at $key; an empty string is accepted.
     */
    private function stringValue(array $payload, string $key): string
    {
        $payloadValue = $payload[$key] ?? null;
        self::assertIsString($payloadValue);
        // The assertion also narrows the value to string for static analysis.

        return $payloadValue;
    }
}

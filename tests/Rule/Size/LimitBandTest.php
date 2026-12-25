<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Rule\Size;

use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Config\RuleSettings;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Engine\Source\SourceFile;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleInterface;
use GruffPhp\Rules\Contracts\SourceTextRuleInterface;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Rules\Size\LimitBand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks lower- and upper-band findings for size and complexity rules under FAMILY-CONTRACT.md section 12.
 * Asserts each band's severity and remediation against the generated fixtures.
 * Additional cases cover constructor limits, advisory data carriers, source-text rule eligibility and tables of values.
 */
final class LimitBandTest extends TestCase
{
    /** Banded rule ids; the averages, halstead volume and maintainability index are routed by measurement instead. */
    private const BANDED = [
        'size.file-length', 'size.class-length', 'size.method-length', 'size.parameter-count', 'size.property-count',
        'size.public-method-count', 'complexity.cognitive', 'complexity.cyclomatic', 'complexity.nesting-depth',
    ];

    /** @var list<string> - Temporary fixture paths removed after each test. */
    private array $paths = [];

    /**
     * Remove the generated fixtures.
     *
     * @return void - Removes generated fixture files that still exist.
     */
    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {

            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * Supplies lower- and upper-band sources and expected advice for each rule.
     *
     * @return array<string, array{string, string, string, string, string}> - Rule ID, lower source, upper source, lower advice, upper advice.
     */
    public static function bandCases(): array
    {
        return [
            'file length' => ['size.file-length', self::statements(1100), self::statements(2000), LimitBand::LOWER_FILE, LimitBand::SPLIT_FILE],
            'class length' => ['size.class-length', self::classOfLines(1100), self::classOfLines(2000), LimitBand::LOWER_CLASS, LimitBand::SPLIT_CLASS],
            'method length' => ['size.method-length', self::methodOfStatements(110), self::methodOfStatements(200), LimitBand::LOWER_METHOD, LimitBand::SPLIT_METHOD],
            'parameter count' => ['size.parameter-count', self::functionWithParameters(11), self::functionWithParameters(20), LimitBand::LOWER_PARAMETER, LimitBand::GROUP_PARAMETERS],
            'property count' => ['size.property-count', self::classWithProperties(16), self::classWithProperties(30), LimitBand::LOWER_PROPERTY, LimitBand::SPLIT_CLASS],
            'public method count' => ['size.public-method-count', self::classWithPublicMethods(26), self::classWithPublicMethods(50), LimitBand::LOWER_PUBLIC_METHOD, LimitBand::SPLIT_CLASS],
            'cognitive' => ['complexity.cognitive', self::methodWithBranches(21), self::methodWithBranches(40), LimitBand::LOWER_METHOD, LimitBand::SIMPLIFY_PATH],
            'cyclomatic' => ['complexity.cyclomatic', self::methodWithBranches(20), self::methodWithBranches(39), LimitBand::LOWER_METHOD, LimitBand::SIMPLIFY_PATH],
            'nesting depth' => ['complexity.nesting-depth', self::methodNestedTo(5), self::methodNestedTo(8), LimitBand::LOWER_METHOD, LimitBand::SIMPLIFY_PATH],
        ];
    }

    /**
     * Verify each rule's band, severity and remediation for the lower- and upper-band fixtures.
     *
     * @param string $ruleId - Rule under test.
     * @param string $lowerSource - Source exceeding the rule's default limit in the lower band.
     * @param string $upperSource - Source producing an upper-band finding with default settings.
     * @param string $lowerAdvice - Advice the lower band gives.
     * @param string $upperAdvice - Advice the upper band gives.
     *
     * @return void - Asserts bands, severities, exact advice and the absence of prohibited remediation terms.
     */
    #[DataProvider('bandCases')]
    public function testEachRuleReportsInTwoBands(string $ruleId, string $lowerSource, string $upperSource, string $lowerAdvice, string $upperAdvice): void
    {
        $defaultSeverity = RuleRegistry::defaults()->get($ruleId)->definition()->severityThreshold?->severity;

        $lower = $this->onlyFinding($ruleId, $lowerSource);
        self::assertSame(LimitBand::LOWER, $lower->metadata[LimitBand::KEY]);
        self::assertSame(Severity::Advisory, $lower->severity);
        self::assertSame($lowerAdvice, $lower->remediation);

        $upper = $this->onlyFinding($ruleId, $upperSource);
        self::assertSame(LimitBand::UPPER, $upper->metadata[LimitBand::KEY]);
        self::assertSame($defaultSeverity, $upper->severity);
        self::assertSame($upperAdvice, $upper->remediation);
        self::assertDoesNotMatchRegularExpression('/raise|threshold|ignore|exclude|extract/i', $lower->remediation . ' ' . $upper->remediation);
    }

    /**
     * Verify the lower band is advisory even when configuration sets an error tier the value crosses.
     *
     * @return void - Asserts advisory severity, lower-band metadata and an error-threshold message.
     */
    public function testLowerBandIsAdvisoryWhateverTheConfiguredTier(): void
    {
        $finding = $this->onlyFinding('size.method-length', self::methodOfStatements(35), ['warning' => 30, 'error' => 32]);

        self::assertSame(LimitBand::LOWER, $finding->metadata[LimitBand::KEY]);
        self::assertSame(Severity::Advisory, $finding->severity);
        self::assertStringContainsString('above the error threshold of 32', $finding->message);
    }

    /**
     * Supplies a promoted value object's parameter counts with the band each falls in against the ceiling of 25.
     *
     * @return array<string, array{int, string}> - parameter count, expected band
     */
    public static function valueObjectCases(): array
    {
        return ['just over the ceiling' => [27, LimitBand::LOWER], 'well over the ceiling' => [40, LimitBand::UPPER]];
    }

    /**
     * Verify a promoted value-object constructor is banded against its own ceiling and stays advisory in both bands.
     *
     * @param int $count - Promoted parameters.
     * @param string $band - Band the count falls in.
     *
     * @return void - Asserts the expected band and advisory severity for each promoted-parameter count.
     */
    #[DataProvider('valueObjectCases')]
    public function testValueObjectBandsAgainstItsOwnCeiling(int $count, string $band): void
    {
        $finding = $this->onlyFinding('size.parameter-count', self::valueObject($count));

        self::assertSame($band, $finding->metadata[LimitBand::KEY]);
        self::assertSame(Severity::Advisory, $finding->severity);
    }

    /**
     * Supplies a service constructor's parameter counts with the band and severity each gets against a cap of 5.
     *
     * @return array<string, array{int, string, Severity}> - parameter count, expected band, expected severity
     */
    public static function constructorCapCases(): array
    {
        return [
            'just over the cap' => [6, LimitBand::LOWER, Severity::Advisory],
            'well over the cap' => [8, LimitBand::UPPER, Severity::Error],
        ];
    }

    /**
     * Verify an opted-in constructor cap is the limit its band is measured against.
     *
     * @param int $count - Constructor parameters.
     * @param string $band - Band the count falls in.
     * @param Severity $severity - Severity the finding carries.
     *
     * @return void - Asserts constructor-threshold metadata and the expected band and severity.
     */
    #[DataProvider('constructorCapCases')]
    public function testConstructorCapIsTheLimitInForce(int $count, string $band, Severity $severity): void
    {
        $finding = $this->onlyFinding('size.parameter-count', self::serviceConstructor($count), null, ['constructorMaxParameters' => 5]);

        self::assertSame('constructor-threshold', $finding->metadata['findingKind']);
        self::assertSame($band, $finding->metadata[LimitBand::KEY]);
        self::assertSame($severity, $finding->severity);
    }

    /**
     * Verify a read-only data carrier stays advisory in both bands while its band key still follows the count.
     *
     * @return void - Asserts data-carrier metadata, the expected band and advisory severity for both counts.
     */
    public function testReadonlyDataCarrierStaysAdvisoryInBothBands(): void
    {
        foreach ([16 => LimitBand::LOWER, 30 => LimitBand::UPPER] as $count => $band) {
            $finding = $this->onlyFinding('size.property-count', self::readonlyCarrier($count));
            self::assertSame('readonly-data-carrier', $finding->metadata['findingKind'], "{$count} properties");
            self::assertSame($band, $finding->metadata[LimitBand::KEY], "{$count} properties");
            self::assertSame(Severity::Advisory, $finding->severity, "{$count} properties");
        }
    }

    /**
     * Verify each listed banded rule is not a source-text rule.
     *
     * @return void - Asserts that each listed rule does not implement SourceTextRuleInterface.
     */
    public function testBandedRulesNeverMeasureDataFiles(): void
    {
        $registry = RuleRegistry::defaults();

        foreach (self::BANDED as $ruleId) {
            self::assertNotInstanceOf(SourceTextRuleInterface::class, $registry->get($ruleId), $ruleId);
        }
    }

    /**
     * Verify a PHP file that only returns a table of values is data, while a function in the table or code around it is not.
     *
     * @return void - Asserts silence for the plain table and one finding for each long file with code.
     */
    public function testATableOfValuesIsDataUntilItHoldsCode(): void
    {
        $rows = str_repeat("    'row',\n", 1_001);

        self::assertSame([], $this->findings('size.file-length', "<?php\ndeclare(strict_types=1);\nnamespace App;\nuse App\\Key;\nreturn [\n    Key::NAME => 'Name',\n{$rows}];\n// End of table.\n"));
        $this->onlyFinding('size.file-length', "<?php\nreturn [\n    static fn () => 1,\n{$rows}];\n");
        $this->onlyFinding('size.file-length', "<?php\nfunction rows()\n{\n    return [\n{$rows}];\n}\n");
        $this->onlyFinding('size.file-length', "<?php\necho 'Loading';\nreturn [\n{$rows}];\n");
        $this->onlyFinding('size.file-length', "<?php\nreturn array_filter([\n{$rows}]);\n");
    }

    /**
     * Run one rule over generated source and return its single finding.
     *
     * @param string $ruleId - Rule to run.
     * @param string $source - PHP source to analyse.
     * @param array<string, int|float>|null $thresholds - Warning and error tiers; null keeps the rule's defaults.
     * @param array<string, int|float|bool|string> $options - Option overrides; empty keeps the rule's defaults.
     *
     * @return Finding - The rule's only finding on the source.
     */
    private function onlyFinding(string $ruleId, string $source, ?array $thresholds = null, array $options = []): Finding
    {
        $findings = $this->findings($ruleId, $source, $thresholds, $options);
        self::assertCount(1, $findings, $ruleId);

        return $findings[0];
    }

    /**
     * Run one rule over generated source.
     *
     * @param string $ruleId - Rule to run.
     * @param string $source - PHP source to analyse.
     * @param array<string, int|float>|null $thresholds - Warning and error tiers; null keeps the rule's defaults.
     * @param array<string, int|float|bool|string> $options - Option overrides; empty keeps the rule's defaults.
     *
     * @return list<Finding> - Everything the rule reports on the source.
     */
    private function findings(string $ruleId, string $source, ?array $thresholds = null, array $options = []): array
    {
        $path = tempnam(sys_get_temp_dir(), 'gruff-band-');
        self::assertIsString($path);
        rename($path, $path . '.php');
        $path .= '.php';
        $this->paths[] = $path;
        file_put_contents($path, $source);

        $registry = RuleRegistry::defaults();
        $rule     = $registry->get($ruleId);
        self::assertInstanceOf(RuleInterface::class, $rule);
        $config   = AnalysisConfig::fromRegistry($registry);
        $current  = $config->ruleSettings($ruleId);
        $config   = $config->withRuleSettings($ruleId, new RuleSettings(
            true,
            $thresholds ?? $current->thresholds,
            array_merge($current->options, $options),
            $thresholds === null ? $current->severityThreshold : null,
        ));
        $unit     = (new PhpFileParser())->parse(new SourceFile($path, 'band.php'));

        return $rule->analyse($unit, new RuleContext(__DIR__ . '/../../..', $config));
    }

    /**
     * Build a file of top-level assignments.
     *
     * @param int $count - Number of assignment lines.
     *
     * @return string - PHP source.
     */
    private static function statements(int $count): string
    {
        $lines = [];
        for ($index = 0; $index < $count; $index++) {
            $lines[] = sprintf('$value%d = %d;', $index, $index);
        }

        return "<?php\n" . implode("\n", $lines) . "\n";
    }

    /**
     * Build a class-length fixture with assignment lines in one method.
     *
     * @param int $lines - Approximate class length in code lines.
     *
     * @return string - PHP source.
     */
    private static function classOfLines(int $lines): string
    {
        $body = [];
        for ($index = 0; $index < $lines - 4; $index++) {
            $body[] = sprintf('        $value%d = %d;', $index, $index);
        }

        return "<?php\nfinal class BandClass\n{\n    public function run(): void\n    {\n" . implode("\n", $body) . "\n    }\n}\n";
    }

    /**
     * Build a class whose run() method contains the given number of assignment statements.
     *
     * @param int $count - Number of statements.
     *
     * @return string - PHP source.
     */
    private static function methodOfStatements(int $count): string
    {
        $body = [];
        for ($index = 0; $index < $count; $index++) {
            $body[] = sprintf('        $value%d = %d;', $index, $index);
        }

        return "<?php\nfinal class BandMethod\n{\n    public function run(): void\n    {\n" . implode("\n", $body) . "\n    }\n}\n";
    }

    /**
     * Build a function taking the given number of parameters.
     *
     * @param int $count - Number of parameters.
     *
     * @return string - PHP source.
     */
    private static function functionWithParameters(int $count): string
    {
        $params = [];
        for ($index = 0; $index < $count; $index++) {
            $params[] = sprintf('int $p%d', $index);
        }

        return "<?php\nfunction band(" . implode(', ', $params) . "): void\n{\n}\n";
    }

    /**
     * Build a class declaring the given number of properties.
     *
     * @param int $count - Number of properties.
     *
     * @return string - PHP source.
     */
    private static function classWithProperties(int $count): string
    {
        $props = [];
        for ($index = 0; $index < $count; $index++) {
            $props[] = sprintf('    public int $p%d = %d;', $index, $index);
        }

        return "<?php\nclass BandProperties\n{\n" . implode("\n", $props) . "\n}\n";
    }

    /**
     * Build a class with the given number of public methods.
     *
     * @param int $count - Number of public methods.
     *
     * @return string - PHP source.
     */
    private static function classWithPublicMethods(int $count): string
    {
        $methods = [];
        for ($index = 0; $index < $count; $index++) {
            $methods[] = sprintf('    public function m%d(): int { return %d; }', $index, $index);
        }

        return "<?php\nclass BandMethods\n{\n" . implode("\n", $methods) . "\n}\n";
    }

    /**
     * Build a method of flat branches that do work, so neither flat-guard softening nor nesting applies.
     *
     * @param int $count - Number of if statements.
     *
     * @return string - PHP source.
     */
    private static function methodWithBranches(int $count): string
    {
        $body = [];
        for ($index = 0; $index < $count; $index++) {
            $body[] = sprintf('        if ($flag === %d) { $total += %d; }', $index, $index);
        }

        return "<?php\nfinal class BandBranches\n{\n    public function run(int \$flag): int\n    {\n        \$total = 0;\n"
            . implode("\n", $body) . "\n        return \$total;\n    }\n}\n";
    }

    /**
     * Build a method whose if statements nest the given number of levels.
     *
     * @param int $depth - Number of nested if blocks to emit in the generated method.
     *
     * @return string - PHP source.
     */
    private static function methodNestedTo(int $depth): string
    {
        return "<?php\nfinal class BandNesting\n{\n    public function run(bool \$flag): void\n    {\n"
            . str_repeat("if (\$flag) {\n", $depth) . "echo 1;\n" . str_repeat("}\n", $depth) . "    }\n}\n";
    }

    /**
     * Build a final readonly value object whose constructor promotes the given number of parameters.
     *
     * @param int $count - Number of promoted parameters.
     *
     * @return string - PHP source.
     */
    private static function valueObject(int $count): string
    {
        $params = [];
        for ($index = 0; $index < $count; $index++) {
            $params[] = sprintf('public int $p%d', $index);
        }

        return "<?php\nfinal readonly class BandValue\n{\n    public function __construct(" . implode(', ', $params) . ")\n    {\n    }\n}\n";
    }

    /**
     * Build a service class whose constructor takes the given number of dependencies.
     *
     * @param int $count - Number of constructor parameters.
     *
     * @return string - PHP source.
     */
    private static function serviceConstructor(int $count): string
    {
        $params = [];
        for ($index = 0; $index < $count; $index++) {
            $params[] = sprintf('object $dependency%d', $index);
        }

        return "<?php\nfinal class BandService\n{\n    public function __construct(" . implode(', ', $params) . ")\n    {\n    }\n\n    public function run(): void\n    {\n    }\n}\n";
    }

    /**
     * Build a final readonly data carrier with the given number of properties and no behaviour.
     *
     * @param int $count - Number of properties.
     *
     * @return string - PHP source.
     */
    private static function readonlyCarrier(int $count): string
    {
        $props = [];
        for ($index = 0; $index < $count; $index++) {
            $props[] = sprintf('    public int $p%d;', $index);
        }

        return "<?php\nfinal readonly class BandCarrier\n{\n" . implode("\n", $props) . "\n}\n";
    }
}

<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Rule;

use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Config\ConfigLoader;
use GruffPhp\Engine\Config\RuleSettings;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Engine\Source\SourceDiscovery;
use GruffPhp\Engine\Source\SourceFile;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Rules\Complexity\CyclomaticComplexityRule;
use GruffPhp\Rules\Complexity\HalsteadVolumeRule;
use GruffPhp\Rules\Complexity\MaintainabilityIndexRule;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\DeadCode\UnusedPrivateMethodRule;
use GruffPhp\Rules\Docs\MissingReadmeRule;
use GruffPhp\Rules\Docs\ParamCommentRule;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Rules\SensitiveData\DatabaseUrlPasswordRule;
use GruffPhp\Rules\SensitiveData\PiiTestFixtureRule;
use GruffPhp\Rules\Size\ClassLengthRule;
use GruffPhp\Rules\Size\FileLengthRule;
use GruffPhp\Rules\Size\MethodLengthRule;
use GruffPhp\Rules\TestQuality\DiscardedCheckRule;
use GruffPhp\Rules\TestQuality\LoopAssertionWithoutMessageRule;
use GruffPhp\Rules\TestQuality\MockingDomainObjectRule;
use GruffPhp\Rules\TestQuality\NoAssertionsRule;
use GruffPhp\Rules\TestQuality\PhpUnitCoverageSourceMissingRule;
use GruffPhp\Rules\TestQuality\PhpUnitDeprecationsNotFatalRule;
use GruffPhp\Rules\TestQuality\PhpUnitStrictFlagsMissingRule;
use GruffPhp\Rules\TestQuality\SutNotCalledRule;
use GruffPhp\Rules\TestQuality\TestLongerThanSutRule;
use PHPUnit\Framework\TestCase;

/**
 * Pins the default corpus's unit count, finding count and canonical finding payload hash.
 *
 * Separate calibration scans supply rule coverage missing from the default corpus.
 * Together the tests require at least one finding for every registered rule.
 *
 * @phpstan-import-type FindingArray from Finding
 * @phpstan-import-type FindingMetadata from Finding
 */
final class RuleRegressionSnapshotTest extends TestCase
{
    /** Project root used by fixture snapshot tests. */
    private const PROJECT_ROOT = __DIR__ . '/../..';

    /** Saved hashes for the canonical findings in each fixture. */
    private const FIXTURE_SNAPSHOT = __DIR__ . '/RuleRegressionSnapshot.hashes.json';

    /**
     * Verify the default rule registry keeps fixture findings stable.
     *
     * @return void - Checks the fixture and finding counts before saving any requested snapshot refresh.
     */
    public function testDefaultRuleRegistryFindingsStayStableAcrossFixtures(): void
    {
        [$units, $findings, $payload] = $this->analysePaths(['tests/Fixtures']);
        $hashes = $this->fixtureHashes($units, $payload);
        $update = getenv('GRUFF_UPDATE_RULE_SNAPSHOT') === '1';
        if (!$update) {
            $this->assertFixtureSnapshot($hashes);
        }







        // 0.7.0 deletes Security/reflected-xss.php with security.reflected-xss (164 -> 163), then three Security
        // fixtures and Config/security-disable-dangerous.yaml with the three opt-in security rules (163 -> 159).
        self::assertCount(159, $units);








        // The classification decision of 2026-09-25 removed one: synthetic-secrets.php's digit-free mixed-case alphabet run, since a
        // qualifying high-entropy literal now holds a letter and a digit.
































        // Since 2026-11-22: default scans no longer run test-quality.setup-bloat, and
        // complexity.maintainability-index is off by default.

        // Since 2026-11-24: naming.abbreviation-allowlist exempts common 2-3 letter English words and universal
        // technical terms (27 fixture hits such as $sum, $row, $out, $zip, $tag, $map, $ok, $one, $two, $ids, $ssl, $xml, $api).

        // 0.6.0 PR #14 fix (2026-11-25): docs.missing-return-tag now checks line-anchored @return tags instead of substring matches,
        // so ReturnDescriptionFixture::noReturnTagIsClean() (whose prose says "no @return tag at all") is now caught (+1 -> 1948).
        // 0.7.0 turns on security.debug-mode-enabled, security.disabled-ssl-verification and security.header-injection (+15, +6, +30)
        // and adds three security rules, each firing once in the new Security/transport-and-token-checks.php unit (+3 -> 2002).
        // The default-on silent-catch rule adds 16 findings to this fixture corpus.
        // 0.7.0 then deletes security.process-command-construction (-17), security.reflected-xss (-7) and
        // security.timing-safe-comparison (-1), and the deleted Security/reflected-xss.php unit takes one
        // naming.identifier-quality finding with it (-1 -> 1992). The three opt-in rules deleted next report nothing
        // under the default config, but their deleted fixtures held 54 docs and naming findings (-54 -> 1938).
        // After 0.8.0 a block of disabled code gives one finding (-3), an empty private constructor gives none (-1),
        // and neither does a generic name that its key, its method, its object or an interface explains (-15 -> 1919).
        // A file and its only class then ask once for a docblock (-49), and naming.test-naming-consistency alone reports mixed test
        // styles (-2). A second class and a poor test name in two edited fixtures add one finding each (+2 -> 1870).
        // docs.missing-phpdoc then became a warning, which changes hashes but not the count.
        self::assertCount(1870, $findings);

        if ($update) {
            $json = json_encode($hashes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            self::assertSame(strlen($json), file_put_contents(self::FIXTURE_SNAPSHOT, $json));
        }
    }

    /**
     * Hash the canonical findings for each fixture, including fixtures with zero findings.
     *
     * @param list<AnalysisUnit> $units - Parsed fixture units.
     * @param list<FindingArray> $payload - Canonical findings in snapshot order.
     *
     * @return array<string, string> - SHA-256 hashes keyed by fixture path.
     */
    private function fixtureHashes(array $units, array $payload): array
    {
        $groups = [];
        foreach ($units as $unit) {
            $groups[$unit->file->displayPath] = [];
        }
        foreach ($payload as $row) {
            self::assertArrayHasKey($row['file'], $groups, 'Finding did not resolve to a fixture.');
            $groups[$row['file']][] = $row;
        }
        $hashes = array_map(static fn(array $rows): string => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)), $groups);
        ksort($hashes, SORT_STRING);
        return $hashes;
    }

    /**
     * Report every changed, missing or new fixture.
     *
     * @param array<string, string> $hashes - Current hashes keyed by fixture path.
     *
     * @return void - Fails the snapshot test when a fixture differs.
     */
    private function assertFixtureSnapshot(array $hashes): void
    {
        self::assertFileExists(self::FIXTURE_SNAPSHOT, 'Generate with GRUFF_UPDATE_RULE_SNAPSHOT=1.');
        $expected = json_decode((string) file_get_contents(self::FIXTURE_SNAPSHOT), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($expected);
        $differences = [];
        foreach (array_unique([...array_keys($expected), ...array_keys($hashes)]) as $path) {
            if (!isset($hashes[$path])) {
                $differences[] = "missing $path";
            } elseif (!isset($expected[$path])) {
                $differences[] = "new $path";
            } elseif ($hashes[$path] !== $expected[$path]) {
                $differences[] = "changed $path";
            }
        }
        self::assertSame([], $differences, "Fixture findings changed. Review before regenerating with GRUFF_UPDATE_RULE_SNAPSHOT=1.\n" . implode("\n", $differences));
    }

    /**
     * Verify every registered rule has either default-corpus signal or explicit calibration coverage.
     *
     * @return void - Asserts the expected default coverage gaps and that supplemental findings cover each gap.
     */
    public function testDefaultAndSupplementalCalibrationScenariosCoverEveryRegisteredRule(): void
    {
        $registry            = RuleRegistry::defaults();
        [, $defaultFindings] = $this->analysePaths(['tests/Fixtures']);
        $registeredRuleIds   = array_map(static fn($rule): string => $rule->definition()->id, $registry->all());
        $defaultRuleIds      = $this->uniqueRuleIds($defaultFindings);
        $defaultMissing      = array_values(array_diff($registeredRuleIds, $defaultRuleIds));

        self::assertSame([
                             CyclomaticComplexityRule::ID,
                             HalsteadVolumeRule::ID,
                             MaintainabilityIndexRule::ID,
                             UnusedPrivateMethodRule::ID,
                             MissingReadmeRule::ID,
                             ParamCommentRule::ID,
                             DatabaseUrlPasswordRule::ID,
                             PiiTestFixtureRule::ID,
                             ClassLengthRule::ID,
                             FileLengthRule::ID,
                             MethodLengthRule::ID,
                             DiscardedCheckRule::ID,
                             LoopAssertionWithoutMessageRule::ID,
                             MockingDomainObjectRule::ID,
                             NoAssertionsRule::ID,
                             PhpUnitCoverageSourceMissingRule::ID,
                             PhpUnitDeprecationsNotFatalRule::ID,
                             PhpUnitStrictFlagsMissingRule::ID,
                             SutNotCalledRule::ID,
                             TestLongerThanSutRule::ID,
                         ], $defaultMissing);

        $supplementalRuleIds = $this->uniqueRuleIds($this->supplementalCalibrationFindings());

        self::assertSame([], array_values(array_diff($defaultMissing, $supplementalRuleIds)));
    }

    /**
     * Analyse fixture paths and return findings for assertions.
     *
     * @param list<string>        $paths       - Fixture paths to parse and analyse.
     * @param AnalysisConfig|null $config      - Optional config override, or null to use default-registry config.
     * @param string              $projectRoot - Project root used to resolve fixture paths and rule context.
     *
     * @return array{0: list<AnalysisUnit>, 1: list<Finding>, 2: list<FindingArray>} - Parsed units, raw findings and canonical rows, in that order.
     */
    private function analysePaths(
        array           $paths,
        ?AnalysisConfig $config = null,
        string          $projectRoot = self::PROJECT_ROOT,
    ): array {
        $registry      = RuleRegistry::defaults();
        $phpFileParser = new PhpFileParser();
        $files         = (new SourceDiscovery($projectRoot))->discover($paths, true)->files;
        $units         = array_map(
            static fn(SourceFile $file): AnalysisUnit => $phpFileParser->parse($file),
            $files,
        );
        $findings = $registry->analyse($units, new RuleContext(
            $projectRoot,
            $config ?? AnalysisConfig::fromRegistry($registry),
        ));
        $payload = $this->canonicalFindingPayload($findings);
        self::assertSame(count($files), count($units));

        return [$units, $findings, $payload];
    }

    /**
     * Build supplemental calibration findings for the test fixture.
     *
     * @return list<Finding> - All findings from supplemental scans, including rules already represented in the default corpus.
     */
    private function supplementalCalibrationFindings(): array
    {
        $registry = RuleRegistry::defaults();
        $findings = [];

        array_push(
               $findings,
            // Rooted at tests/Fixtures, so the maintainability index, which skips test paths, reads these as source files.
            ...$this->analysePaths(
            ['Complexity'],
            (new ConfigLoader(self::PROJECT_ROOT))->load('tests/Fixtures/Config/complexity-low-thresholds.yaml', $registry),
            self::PROJECT_ROOT . '/tests/Fixtures',
        )[1],
        );
        array_push(
               $findings,
            ...$this->analysePaths(
            ['tests/Fixtures/Size'],
            (new ConfigLoader(self::PROJECT_ROOT))->load('tests/Fixtures/Config/size-low-thresholds.yaml', $registry),
        )[1],
        );
        array_push(
               $findings,
            ...$this->missingReadmeFindings(),
            ...$this->discardedConstraintFindings(),
            ...$this->paramCommentFindings(),
            ...$this->phpUnitConfigCalibrationFindings(),
            ...$this->analysePaths(
            ['tests/Fixtures/TestQuality/mocking-domain-object.php'],
            (new ConfigLoader(self::PROJECT_ROOT))->load('tests/Fixtures/Config/enable-mocking-domain-object.yaml', $registry),
        )[1],
            ...$this->analysePaths(
            ['tests/Fixtures/TestQuality/testdox-readability.php'],
            (new ConfigLoader(self::PROJECT_ROOT))->load('tests/Fixtures/Config/enable-testdox-readability.yaml', $registry),
        )[1],
            // Enable opt-in rules so the coverage assertion can include their findings.
            ...$this->analysePaths(
            ['tests/Fixtures/Security', 'tests/Fixtures/DeadCode', 'tests/Fixtures/SensitiveData', 'tests/Fixtures/TestQuality'],
            (new ConfigLoader(self::PROJECT_ROOT))->load('tests/Fixtures/Config/enable-default-off-rules.yaml', $registry),
        )[1],
        );

        return $findings;
    }

    /**
     * @return list<Finding> - Opt-in findings for an explicitly parsed specimen outside normal PHP discovery.
     */
    private function discardedConstraintFindings(): array
    {
        $path = 'tests/Fixtures/TestQuality/discarded-constraints.php.sample';
        $unit = (new PhpFileParser())->parse(new SourceFile(self::PROJECT_ROOT . '/' . $path, $path));
        $registry = RuleRegistry::defaults();
        $config = (new ConfigLoader(self::PROJECT_ROOT))->load('tests/Fixtures/Config/enable-default-off-rules.yaml', $registry);

        return $registry->analyse([$unit], new RuleContext(self::PROJECT_ROOT, $config));
    }

    /**
     * Collect findings from a summarised function whose bare parameter tag is not in a tags-only block.
     *
     * @return list<Finding> - All findings from the synthetic source, with docs.param-comment explicitly enabled.
     */
    private function paramCommentFindings(): array
    {
        $root = $this->tempDir();

        try {
            self::assertTrue(mkdir($root . '/src', 0777, true));
            file_put_contents(
                $root . '/src/Example.php',
                "<?php\n\n/**\n * Example of a summarised function with a bare parameter tag.\n */\n\n"
                . "/**\n * Doubles a value.\n *\n * @param int \$value\n *\n * @return int The doubled value.\n */\n"
                . "function doubled(int \$value): int\n{\n    return \$value * 2;\n}\n",
            );
            $config = AnalysisConfig::fromRegistry(RuleRegistry::defaults())
                ->withRuleSettings(ParamCommentRule::ID, new RuleSettings(true, []));

            return $this->analysePaths(['src/Example.php'], $config, $root)[1];
        } finally {
            $this->removeDir($root);
        }
    }

    /**
     * Build missing readme findings for the test fixture.
     *
     * @return list<Finding> - All findings from a synthetic src tree with no README.
     */
    private function missingReadmeFindings(): array
    {
        $root = $this->tempDir();

        try {
            self::assertTrue(mkdir($root . '/src', 0777, true));
            file_put_contents($root . '/src/Example.php', "<?php\n\nfinal class Example {}\n");

            return $this->analysePaths(['src/Example.php'], projectRoot: $root)[1];
        } finally {
            $this->removeDir($root);
        }
    }

    /**
     * Build PHPUnit configuration calibration findings for the test fixture.
     *
     * @return list<Finding> - All findings for non-candidates.php analysed with the lax PHPUnit project root.
     */
    private function phpUnitConfigCalibrationFindings(): array
    {
        $registry = RuleRegistry::defaults();
        $unit     = (new PhpFileParser())->parse(new SourceFile(
                                                     self::PROJECT_ROOT . '/tests/Fixtures/TestQuality/non-candidates.php',
                                                     'tests/Fixtures/TestQuality/non-candidates.php',
                                                 ));

        return $registry->analyse(
            [$unit],
            new RuleContext(
                self::PROJECT_ROOT . '/tests/Fixtures/PhpUnitConfig/lax',
                AnalysisConfig::fromRegistry($registry),
            ),
        );
    }

    /**
     * List unique rule identifiers present in finding output.
     *
     * @param list<Finding> $findings - Findings whose rule ids feed the supplemental coverage assertion.
     *
     * @return list<string> - the de-duplicated rule ids in stable ascending string order; empty when no findings
     */
    private function uniqueRuleIds(array $findings): array
    {
        $ruleIds = array_values(array_unique(array_map(
                                                 static fn(Finding $finding): string => $finding->ruleId,
                                                 $findings,
                                             )));
        sort($ruleIds, SORT_STRING);

        return $ruleIds;
    }

    /**
     * Normalize findings to stable arrays for regression snapshots.
     *
     * @param list<Finding> $findings - Findings to convert into canonical snapshot payload rows.
     *
     * @return list<FindingArray> - rows sorted into a canonical order so reordered findings still hash identically
     */
    private function canonicalFindingPayload(array $findings): array
    {
        $payload = array_map(
            static fn(Finding $finding): array => self::canonicalFindingArray($finding),
            $findings,
        );

        usort($payload, static fn(array $left, array $right): int => $left <=> $right);

        return $payload;
    }

    /**
     * Build a stable finding payload row for snapshot hashing.
     *
     * @param Finding $finding - Finding to serialize with sorted top-level and metadata-map keys.
     *
     * @return FindingArray - the finding payload with top-level keys sorted so equal findings serialise byte-for-byte alike
     */
    private static function canonicalFindingArray(Finding $finding): array
    {
        $findingPayload = $finding->toArray();

        if (is_array($findingPayload['metadata'])) {
            $findingPayload['metadata'] = self::canonicalMetadata($findingPayload['metadata']);
        }

        ksort($findingPayload, SORT_STRING);

        return $findingPayload;
    }

    /**
     * Sorts top-level and immediate nested map keys so equivalent metadata produces a stable regression snapshot.
     *
     * @param FindingMetadata $metadata - Metadata to sort by its top-level and immediate nested map keys.
     *
     * @return FindingMetadata - Metadata with top-level and immediate nested map keys sorted for a stable snapshot hash.
     */
    private static function canonicalMetadata(array $metadata): array
    {
        foreach ($metadata as $key => $value) {
            if (is_array($value) && !array_is_list($value)) {
                ksort($value, SORT_STRING);
            }

            $metadata[$key] = $value;
        }

        ksort($metadata, SORT_STRING);

        return $metadata;
    }

    /**
     * Create a temporary directory for filesystem assertions.
     *
     * @return string - path to a freshly created, uniquely named temp directory for the caller to populate
     */
    private function tempDir(): string
    {
        $path = sys_get_temp_dir() . '/gruff-rule-calibration-' . bin2hex(random_bytes(6));

        self::assertTrue(mkdir($path));

        return $path;
    }

    /**
     * Remove a temporary directory tree.
     *
     * @param string $path - Temporary directory root to clean up; non-directory paths are ignored.
     *
     * @return void - Recursively removes entries and attempts to remove the directory.
     */
    private function removeDir(string $path): void
    {
        if (!is_dir($path)) {

            return;
        }

        $items = scandir($path);
        self::assertIsArray($items);

        foreach ($items as $directoryEntry) {
            if ($directoryEntry === '.' || $directoryEntry === '..') {
                continue;
            }

            $child = $path . '/' . $directoryEntry;
            if (is_dir($child) && !is_link($child)) {
                $this->removeDir($child);
                continue;
            }

            unlink($child);
        }

        rmdir($path);
    }
}

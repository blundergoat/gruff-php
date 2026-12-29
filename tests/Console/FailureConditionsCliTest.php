<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Integration coverage for CLI finding-count gates and their reported failure reasons.
 * Checks severity and total caps through exit codes, JSON fields, and rendered text.
 * Also checks explicit --fail-on precedence and which gates an undocumented declaration trips.
 */
final class FailureConditionsCliTest extends CliTestCase
{
    /**
     * Number of warning findings the gate fixture's three undocumented methods emit.
     */
    private const FIXTURE_WARNING_COUNT = 3;

    /**
     * Project root of the throwaway gate fixture created per test.
     */
    private string $project = '';

    /**
     * Build a temporary project whose source file contains three undocumented public methods.
     *
     * @return void - Writes the README and the three-method Gate fixture into a new temporary project.
     */
    protected function setUp(): void
    {
        $this->project = $this->tempDir();
        $this->writeProjectFile('README.md', "Gate fixture.\n");
        $this->writeProjectFile(
            'src/Gate.php',
            "<?php\n\nnamespace Demo;\n\n/**\n * Gate fixture with three undocumented public methods.\n */\nclass Gate\n{\n    public function alpha(int \$first): int\n    {\n        return \$first;\n    }\n\n    public function bravo(int \$second): int\n    {\n        return \$second;\n    }\n\n    public function charlie(int \$third): int\n    {\n        return \$third;\n    }\n}\n",
        );
    }

    /**
     * Remove fixture state so later tests cannot observe this temporary project.
     *
     * @return void - Removes the temporary project created for the test.
     */
    protected function tearDown(): void
    {
        $this->removeDir($this->project);
    }

    /**
     * Verify an under-cap run succeeds without an array-valued failure reason.
     *
     * @throws JsonException - When the CLI output cannot be decoded as JSON.
     *
     * @return void - Asserts exit code 0 and a null result from failureReason().
     */
    public function testCountGatePassesWhenUnderCap(): void
    {
        $this->writeProjectFile('gate.yaml', "schemaVersion: gruff-php.config.v0.1\nfailureConditions:\n  severityThresholds:\n    warning: 5\n");

        $process = $this->runGruff(['analyse', 'src', '--config', 'gate.yaml', '--format', 'json']);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertNull($this->failureReason($this->decodeJsonOutput($process)));
    }

    /**
     * Verify exceeding a severity cap reports a structured failure reason in JSON output.
     *
     * @throws JsonException - When the CLI output cannot be decoded as JSON.
     *
     * @return void - Asserts exit code 1 and the warning threshold kind, fixture count, and configured cap.
     */
    public function testCountGateReportsStructuredFailureReason(): void
    {
        $warningCap = 2;
        $this->writeProjectFile('gate.yaml', sprintf(
            "schemaVersion: gruff-php.config.v0.1\nfailureConditions:\n  severityThresholds:\n    warning: %d\n",
            $warningCap,
        ));

        $jsonRun = $this->runGruff(['analyse', 'src', '--config', 'gate.yaml', '--format', 'json']);
        $jsonRun->run();

        self::assertSame(1, $jsonRun->getExitCode());
        $failureReason = $this->failureReason($this->decodeJsonOutput($jsonRun));
        self::assertIsArray($failureReason);
        self::assertSame('warning', $failureReason['thresholdKind'] ?? null);
        self::assertSame(self::FIXTURE_WARNING_COUNT, $failureReason['count'] ?? null);
        self::assertSame($warningCap, $failureReason['cap'] ?? null);
    }

    /**
     * Verify the rendered text output explains the tripped severity cap.
     *
     * @return void - Asserts the expected warning count and cap appear in the failure message.
     */
    public function testCountGateRendersFailureReasonInText(): void
    {
        $this->writeProjectFile('gate.yaml', "schemaVersion: gruff-php.config.v0.1\nfailureConditions:\n  severityThresholds:\n    warning: 2\n");

        $textRun = $this->runGruff(['analyse', 'src', '--config', 'gate.yaml', '--format', 'text']);
        $textRun->run();

        self::assertStringContainsString('Failed: 3 warning finding(s) exceed the cap of 2.', $textRun->getOutput());
    }

    /**
     * Verify a total cap below the fixture's finding count fails the run.
     *
     * @throws JsonException - When the CLI output cannot be decoded as JSON.
     *
     * @return void - Asserts exit code 1 and a failure reason whose threshold kind is total.
     */
    public function testTotalCapFails(): void
    {
        $this->writeProjectFile('gate.yaml', "schemaVersion: gruff-php.config.v0.1\nfailureConditions:\n  total: 2\n");

        $process = $this->runGruff(['analyse', 'src', '--config', 'gate.yaml', '--format', 'json']);
        $process->run();

        self::assertSame(1, $process->getExitCode());
        $failureReason = $this->failureReason($this->decodeJsonOutput($process));
        self::assertIsArray($failureReason);
        self::assertSame('total', $failureReason['thresholdKind'] ?? null);
    }

    /**
     * Verify --fail-on none overrides the configured warning cap.
     *
     * @return void - Asserts a successful exit with --fail-on none and a warning cap of two.
     */
    public function testExplicitFailOnOverridesFailureConditions(): void
    {
        $this->writeProjectFile('gate.yaml', "schemaVersion: gruff-php.config.v0.1\nfailureConditions:\n  severityThresholds:\n    warning: 2\n");

        $process = $this->runGruff(['analyse', 'src', '--config', 'gate.yaml', '--fail-on', 'none', '--format', 'json']);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    /**
     * Verify an undocumented declaration blocks a warning gate and clears an error gate, wherever the file lives.
     *
     * @param string $path   - Project-relative file, which decides whether it counts as production or test code.
     * @param string $source - PHP source holding one undocumented method or named function.
     *
     * @return void - Asserts exit 0 with --fail-on error and exit 1 with --fail-on warning.
     */
    #[DataProvider('undocumentedDeclarations')]
    public function testMissingPhpdocBlocksOnlyAWarningGate(string $path, string $source): void
    {
        $this->writeProjectFile($path, $source);

        // Example: `--fail-on error` lets the undocumented declaration through, and `--fail-on warning` stops it.
        foreach (['error' => 0, 'warning' => 1] as $gate => $expectedExit) {
            $process = $this->runGruff(['analyse', $path, '--no-config', '--include-rule', 'docs.missing-phpdoc', '--fail-on', $gate]);
            $process->run();

            self::assertSame($expectedExit, $process->getExitCode(), $gate . ': ' . $process->getOutput());
        }
    }

    /**
     * Undocumented methods and functions in production and test files.
     *
     * @return array<string, array{string, string}> - Case name to file path and PHP source.
     */
    public static function undocumentedDeclarations(): array
    {
        $method   = "<?php\n\nclass Box\n{\n    public function open(): int\n    {\n        return 1;\n    }\n}\n";
        $function = "<?php\n\nfunction open_box(): int\n{\n    return 1;\n}\n";

        return [
            'production method'   => ['src/Box.php', $method],
            'production function' => ['src/open_box.php', $function],
            'test method'         => ['tests/BoxTest.php', $method],
            'test function'       => ['tests/helpers.php', $function],
        ];
    }

    /**
     * Verify `failOn.analyse` gives a team the same choice between blocking and passing undocumented methods.
     *
     * @return void - Asserts exit 0 with an error gate and exit 1 with a warning gate from the config file.
     */
    public function testConfiguredGateDecidesWhetherMissingPhpdocBlocks(): void
    {
        foreach (['error' => 0, 'warning' => 1] as $gate => $expectedExit) {
            $this->writeProjectFile('gate.yaml', "schemaVersion: gruff-php.config.v0.1\nfailOn:\n  analyse: $gate\n");

            $process = $this->runGruff(['analyse', 'src', '--config', 'gate.yaml', '--include-rule', 'docs.missing-phpdoc']);
            $process->run();

            self::assertSame($expectedExit, $process->getExitCode(), $gate . ': ' . $process->getOutput());
        }
    }

    /**
     * Verify --fail-on error still stops a scan for a rule whose default is error.
     *
     * @return void - Asserts exit code 1 for a file crowded with TODO comments.
     */
    public function testFailOnErrorStillStopsAnErrorRule(): void
    {
        $this->writeProjectFile('src/Crowded.php', "<?php\n" . str_repeat("// TODO: finish this.\n", 11));

        $process = $this->runGruff(['analyse', 'src/Crowded.php', '--no-config', '--fail-on', 'error', '--format', 'json']);
        $process->run();

        self::assertSame(1, $process->getExitCode());
    }

    /**
     * Build a gruff-php subprocess rooted at the temporary fixture project.
     *
     * @param list<string> $args - CLI arguments passed after the binary.
     *
     * @return Process - Configured but unstarted process.
     */
    private function runGruff(array $args): Process
    {
        return new Process(
            array_merge([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php'], $args),
            $this->project,
        );
    }

    /**
     * Read the PHP failure-reason array, asserting that any returned entries have string keys.
     *
     * @param array<string, mixed> $report - Decoded analysis report to inspect for extensions.php.topLevel.failureReason.
     *
     * @return array<string, mixed>|null - The array, including an empty array; null if any path component is absent or not an array.
     */
    private function failureReason(array $report): ?array
    {
        $extensions = $report['extensions'] ?? null;
        if (!is_array($extensions)) {
            return null;
        }

        $phpExtensions = $extensions['php'] ?? null;
        if (!is_array($phpExtensions)) {
            return null;
        }

        $topLevel = $phpExtensions['topLevel'] ?? null;
        if (!is_array($topLevel)) {
            return null;
        }

        $failureReason = $topLevel['failureReason'] ?? null;

        return is_array($failureReason) ? $this->decodedJsonObject($failureReason) : null;
    }

    /**
     * Write a fixture file, creating parent directories as needed.
     *
     * @param string $path - Project-relative file path.
     * @param string $contents - Bytes to write, replacing any existing file contents.
     *
     * @return void - Writes the fixture file, creating and checking missing parent directories first.
     */
    private function writeProjectFile(string $path, string $contents): void
    {
        $absolutePath = $this->project . '/' . $path;
        $directory    = dirname($absolutePath);

        if (!is_dir($directory)) {
            self::assertTrue(mkdir($directory, 0777, true));
        }

        file_put_contents($absolutePath, $contents);
    }
}

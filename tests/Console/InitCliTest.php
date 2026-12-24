<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use GruffPhp\Engine\Config\ConfigLoader;
use GruffPhp\Rules\Docs\MissingPropertyPhpdocRule;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * Exercises init in temporary projects, checking generated configuration and CLI guidance.
 * Covers overwrite refusal, --force, legacy files, and --project-root placement.
 * Checks selected defaults, preserved local policy, and rejection of invalid existing configuration.
 */
final class InitCliTest extends CliTestCase
{
    /**
     * The generated defaults leave `.github/**` available for text checks.
     *
     * @var list<string> - Expected paths.ignore entries for the default-config assertion.
     */
    private const DEFAULT_IGNORED_PATHS = [
        '.agents/**',
        '.antigravitycli/**',
        '.claude/**',
        '.codex/**',
        '.goat-flow/**',
        'history.json',
        'infection-report.json',
        'src/Vendor/**',
        'tests/Fixtures/**',
    ];

    /**
     * Verify init writes a default config file at the project root.
     *
     * @return void - Asserts config creation, CLI guidance, and selected generated defaults.
     */
    public function testInitWritesDefaultConfigFile(): void
    {
        $project = $this->tempDir();

        try {
            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'init',
                                   ], $project);
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

            $configPath = $project . '/' . ConfigLoader::DEFAULT_CONFIG_FILE;
            self::assertFileExists($configPath);
            self::assertStringContainsString('Wrote ' . $configPath, $process->getOutput());
            self::assertStringContainsString('Next steps:', $process->getOutput());
            self::assertStringContainsString('gruff-php analyse --generate-baseline', $process->getOutput());
            self::assertStringContainsString('known debt', $process->getOutput());
            self::assertStringContainsString('gruff-php analyse --no-baseline', $process->getOutput());

            $decoded = $this->decodedConfig($configPath);
            $this->assertGeneratedConfigShape($decoded);
            $this->assertIgnoredPaths(self::DEFAULT_IGNORED_PATHS, $decoded);
            $this->assertCognitiveComplexityDefault($decoded);
            $this->assertRequestedRuleOptionDefaults($decoded);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify init refuses to overwrite an existing config file.
     *
     * @return void - Asserts a failing exit, an existence diagnostic, and unchanged file contents.
     */
    public function testInitRefusesToOverwriteExistingFile(): void
    {
        $project    = $this->tempDir();
        $configPath = $project . '/' . ConfigLoader::DEFAULT_CONFIG_FILE;

        try {
            file_put_contents($configPath, "# existing\n");

            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'init',
                                   ], $project);
            $process->run();

            self::assertNotSame(0, $process->getExitCode());
            self::assertStringContainsString('already exists', $process->getErrorOutput() . $process->getOutput());
            self::assertSame("# existing\n", file_get_contents($configPath));
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify --force overwrites an existing config file.
     *
     * @return void - Asserts successful replacement and the known-debt message.
     */
    public function testInitForceOverwritesExistingFile(): void
    {
        $project    = $this->tempDir();
        $configPath = $project . '/' . ConfigLoader::DEFAULT_CONFIG_FILE;

        try {
            file_put_contents($configPath, "# existing\n");

            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'init',
                                       '--force',
                                   ], $project);
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

            $contents = $this->configContents($configPath);
            self::assertStringStartsWith('# .gruff-php.yaml', $contents);
            self::assertStringNotContainsString('# existing', $contents);
            self::assertStringContainsString('known debt', $process->getOutput());
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify init refuses when a legacy .gruff.yaml exists without --force.
     *
     * @return void - Asserts rejection, preserved legacy contents, and absence of the preferred config.
     */
    public function testInitRefusesWhenLegacyConfigPresent(): void
    {
        $project    = $this->tempDir();
        $legacyPath = $project . '/' . ConfigLoader::LEGACY_DEFAULT_CONFIG_FILE;

        try {
            file_put_contents($legacyPath, "# legacy\n");

            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'init',
                                   ], $project);
            $process->run();

            self::assertNotSame(0, $process->getExitCode());
            self::assertStringContainsString(
                ConfigLoader::LEGACY_DEFAULT_CONFIG_FILE,
                $process->getErrorOutput() . $process->getOutput(),
            );
            self::assertSame("# legacy\n", file_get_contents($legacyPath));
            self::assertFileDoesNotExist($project . '/' . ConfigLoader::DEFAULT_CONFIG_FILE);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify --force writes the preferred config alongside an existing legacy file.
     *
     * @return void - Asserts the legacy contents remain unchanged and the preferred config exists.
     */
    public function testInitForceWritesAlongsideLegacyConfig(): void
    {
        $project    = $this->tempDir();
        $legacyPath = $project . '/' . ConfigLoader::LEGACY_DEFAULT_CONFIG_FILE;

        try {
            file_put_contents($legacyPath, "# legacy\n");

            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'init',
                                       '--force',
                                   ], $project);
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            self::assertSame("# legacy\n", file_get_contents($legacyPath));
            self::assertFileExists($project . '/' . ConfigLoader::DEFAULT_CONFIG_FILE);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify --project-root writes the config into the supplied directory, not CWD.
     *
     * @return void - Asserts config creation in the supplied project directory and absence from CWD.
     */
    public function testInitWritesToProjectRootOption(): void
    {
        $cwd     = $this->tempDir();
        $project = $this->tempDir();

        try {
            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'init',
                                       '--project-root',
                                       $project,
                                   ], $cwd);
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            self::assertFileExists($project . '/' . ConfigLoader::DEFAULT_CONFIG_FILE);
            self::assertFileDoesNotExist($cwd . '/' . ConfigLoader::DEFAULT_CONFIG_FILE);
        } finally {
            $this->removeDir($cwd);
            $this->removeDir($project);
        }
    }

    /**
     * Verify --force preserves an existing path ignore list.
     *
     * @return void - Asserts the custom ignore list survives and the cognitive rule uses its expected default.
     */
    public function testInitForcePreservesExistingPathIgnores(): void
    {
        $project    = $this->tempDir();
        $configPath = $project . '/' . ConfigLoader::DEFAULT_CONFIG_FILE;

        try {
            $this->writeConfigWithCustomPathIgnores($configPath);

            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'init',
                                       '--force',
                                   ], $project);
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

            $decoded = $this->decodedConfig($configPath);
            $this->assertIgnoredPaths(['custom/cache/**', '.local-agent/**'], $decoded);
            $this->assertCognitiveComplexityDefault($decoded);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify the scaffold emits the canonical schemaVersion + binary-default failOn block.
     *
     * @return void - Asserts the expected schemaVersion and analyse, report, and dashboard failOn values.
     */
    public function testInitEmitsSchemaVersionAndFailOnBlock(): void
    {
        $project = $this->tempDir();

        try {
            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'init',
                                   ], $project);
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

            $configPath = $project . '/' . ConfigLoader::DEFAULT_CONFIG_FILE;
            $decoded    = $this->decodedConfig($configPath);

            self::assertSame('gruff-php.config.v0.1', $decoded['schemaVersion'] ?? null);
            self::assertSame(
                ['analyse' => 'advisory', 'report' => 'none', 'dashboard' => 'none'],
                $decoded['failOn'] ?? null,
            );
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify --force preserves the configured failOn values.
     *
     * @return void - Asserts analyse, report, and dashboard retain their configured thresholds.
     */
    public function testInitForcePreservesExistingFailOnBlock(): void
    {
        $project    = $this->tempDir();
        $configPath = $project . '/' . ConfigLoader::DEFAULT_CONFIG_FILE;

        try {
            file_put_contents($configPath, implode("\n", [
                'schemaVersion: gruff-php.config.v0.1',
                'failOn:',
                '    analyse: error',
                '    report: warning',
                '    dashboard: warning',
                '',
            ]));

            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'init',
                                       '--force',
                                   ], $project);
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

            $decoded = $this->decodedConfig($configPath);
            self::assertSame(
                ['analyse' => 'error', 'report' => 'warning', 'dashboard' => 'warning'],
                $decoded['failOn'] ?? null,
            );
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify --force refuses to regenerate when the existing schemaVersion is a deliberate downgrade.
     *
     * @return void - Asserts failure, schema diagnostics, and unchanged config contents.
     */
    public function testInitForceRejectsExistingDowngradedSchemaVersion(): void
    {
        $project    = $this->tempDir();
        $configPath = $project . '/' . ConfigLoader::DEFAULT_CONFIG_FILE;

        try {
            file_put_contents($configPath, "schemaVersion: gruff-php.config.v0.0\n");

            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'init',
                                       '--force',
                                   ], $project);
            $process->run();

            self::assertNotSame(0, $process->getExitCode());
            self::assertStringContainsString('schemaVersion', $process->getOutput() . $process->getErrorOutput());
            self::assertStringContainsString('gruff-php.config.v0.0', $process->getOutput() . $process->getErrorOutput());
            self::assertSame("schemaVersion: gruff-php.config.v0.0\n", file_get_contents($configPath));
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify --force rejects a hand-edited block that names a non-gating command.
     *
     * @return void - Asserts failure identifies failOn.summary and leaves the config unchanged.
     */
    public function testInitForceRejectsExistingFailOnWithNonGatingCommand(): void
    {
        $project    = $this->tempDir();
        $configPath = $project . '/' . ConfigLoader::DEFAULT_CONFIG_FILE;
        $original   = "schemaVersion: gruff-php.config.v0.1\nfailOn:\n    summary: error\n";

        try {
            file_put_contents($configPath, $original);

            $process = new Process([
                                       PHP_BINARY,
                                       self::PROJECT_ROOT . '/bin/gruff-php',
                                       'init',
                                       '--force',
                                   ], $project);
            $process->run();

            self::assertNotSame(0, $process->getExitCode());
            self::assertStringContainsString('failOn.summary', $process->getOutput() . $process->getErrorOutput());
            self::assertSame($original, file_get_contents($configPath));
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify --force preserves reviewed sensitiveExclusions entries and refuses malformed ones without clobbering.
     *
     * @return void - Asserts valid exclusions survive forced regeneration and invalid ones fail while preserving the original file.
     */
    public function testInitForcePreservesExistingSensitiveExclusionsAndRejectsMalformedOnes(): void
    {
        $project    = $this->tempDir();
        $configPath = $project . '/' . ConfigLoader::DEFAULT_CONFIG_FILE;

        try {
            $validConfig = implode("\n", [
                'schemaVersion: gruff-php.config.v0.1',
                'sensitiveExclusions:',
                '    - rule: sensitive-data.aws-access-key',
                '      path: tests/Fixtures/SensitiveData/synthetic-secrets.php',
                '      symbol: Demo::sample()',
                '      reason: Synthetic fixture key for scanner tests.',
                '',
            ]);
            file_put_contents($configPath, $validConfig);

            $preserveProcess = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'init', '--force'], $project);
            $preserveProcess->run();

            self::assertSame(0, $preserveProcess->getExitCode(), $preserveProcess->getErrorOutput());
            $decoded = $this->decodedConfig($configPath);
            self::assertSame([
                [
                    'rule' => 'sensitive-data.aws-access-key',
                    'path' => 'tests/Fixtures/SensitiveData/synthetic-secrets.php',
                    'symbol' => 'Demo::sample()',
                    'reason' => 'Synthetic fixture key for scanner tests.',
                ],
            ], $decoded['sensitiveExclusions'] ?? null);

            $invalidConfig = "schemaVersion: gruff-php.config.v0.1\nsensitiveExclusions:\n    - rule: size.file-length\n      path: src/App.php\n      reason: Not a sensitive rule.\n";
            file_put_contents($configPath, $invalidConfig);

            $rejectProcess = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'init', '--force'], $project);
            $rejectProcess->run();

            self::assertNotSame(0, $rejectProcess->getExitCode());
            self::assertStringContainsString('sensitive-data', $rejectProcess->getOutput() . $rejectProcess->getErrorOutput());
            self::assertSame($invalidConfig, file_get_contents($configPath));
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Write an existing config with local path-ignore policy.
     *
     * @param string $configPath - Destination the pre-existing config is written to before init runs.
     *
     * @return void - Writes custom ignore paths and a disabled size.file-length rule.
     */
    private function writeConfigWithCustomPathIgnores(string $configPath): void
    {
        file_put_contents($configPath, implode("\n", [
            'paths:',
            '    ignore:',
            "        - 'custom/cache/**'",
            "        - '.local-agent/**'",
            'rules:',
            '    size.file-length:',
            '        enabled: false',
            '',
        ]));
    }

    /**
     * Decode generated YAML config for assertions.
     *
     * @param string $configPath - Path of the config init generated, read back for assertions.
     *
     * @return array<string, mixed> - parsed config narrowed to string keys; values stay mixed for structural assertions
     */
    private function decodedConfig(string $configPath): array
    {
        $contents = $this->configContents($configPath);
        self::assertStringStartsWith('# .gruff-php.yaml', $contents);
        self::assertStringContainsString('paths.ignore', $contents);
        self::assertStringContainsString('gruff-php analyse --generate-baseline', $contents);

        $decoded = Yaml::parse($contents);

        return $this->stringKeyedArray($decoded);
    }

    /**
     * Assert the top-level generated config sections exist.
     *
     * @param array<string, mixed> $decoded - Parsed config payload.
     *
     * @return void - Asserts the presence of each required top-level config key.
     */
    private function assertGeneratedConfigShape(array $decoded): void
    {
        self::assertArrayHasKey('schemaVersion', $decoded);
        self::assertArrayHasKey('minimumPhpVersion', $decoded);
        self::assertArrayHasKey('failOn', $decoded);
        self::assertArrayHasKey('paths', $decoded);
        self::assertArrayHasKey('allowlists', $decoded);
        self::assertArrayHasKey('selection', $decoded);
        self::assertArrayHasKey('rules', $decoded);
    }

    /**
     * Assert configured path ignores match the expected list.
     *
     * @param list<string>         $expectedPaths - Exact ordered list expected in paths.ignore.
     * @param array<string, mixed> $decoded       - Parsed config payload.
     *
     * @return void - Asserts paths.ignore equals the expected list, including order.
     */
    private function assertIgnoredPaths(array $expectedPaths, array $decoded): void
    {
        $paths = $this->stringKeyedArray($decoded['paths'] ?? null);
        self::assertSame($expectedPaths, $paths['ignore'] ?? null);
    }

    /**
     * Assert one representative registry default is emitted.
     *
     * @param array<string, mixed> $decoded - Parsed config payload.
     *
     * @return void - Asserts the cognitive rule is enabled with threshold 20 and error severity.
     */
    private function assertCognitiveComplexityDefault(array $decoded): void
    {
        $rules = $this->stringKeyedArray($decoded['rules'] ?? null);
        self::assertArrayHasKey('complexity.cognitive', $rules);
        self::assertSame(
            ['enabled' => true, 'threshold' => 20, 'severity' => 'error'],
            $rules['complexity.cognitive'],
        );
    }

    /**
     * Assert the requested configurable rules emit their complete defaults.
     *
     * @param array<string, mixed> $decoded - Parsed config payload.
     *
     * @return void - Asserts the selected rules' enabled states and option arrays.
     */
    private function assertRequestedRuleOptionDefaults(array $decoded): void
    {
        $rules = $this->stringKeyedArray($decoded['rules'] ?? null);

        foreach (['docs.missing-param-tag', 'docs.return-comment', 'docs.missing-phpdoc'] as $ruleId) {
            self::assertSame(['enabled' => true, 'options' => ['everyCallable' => true]], $rules[$ruleId] ?? null);
        }
        self::assertSame(['enabled' => true, 'options' => ['everyCallable' => false]], $rules['docs.param-comment'] ?? null);

        self::assertSame(
            ['enabled' => true, 'options' => ['acceptLineComments' => false]],
            $rules[MissingPropertyPhpdocRule::ID] ?? null,
        );
    }

    /**
     * Assert a decoded YAML value is an array keyed by strings.
     *
     * @param mixed $decodedValue - Raw YAML decode result asserted to be a string-keyed array.
     *
     * @return array<string, mixed> - the same entries re-typed as a string-keyed array once every key is verified to be a string
     */
    private function stringKeyedArray(mixed $decodedValue): array
    {
        self::assertIsArray($decodedValue);

        $result = [];
        foreach ($decodedValue as $key => $entry) {
            self::assertIsString($key);
            $result[$key] = $entry;
        }

        return $result;
    }

    /**
     * Read generated config file contents for assertions.
     *
     * @param string $configPath - Generated config file path.
     *
     * @return string - Raw file text; the string assertion rejects false when reading fails.
     */
    private function configContents(string $configPath): string
    {
        $contents = file_get_contents($configPath);
        self::assertIsString($contents);

        return $contents;
    }
}

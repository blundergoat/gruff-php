<?php

declare(strict_types=1);

namespace GruffPhp\Cli\Command;

use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Config\ConfigException;
use GruffPhp\Engine\Config\ConfigLoader;
use GruffPhp\Engine\Config\SeverityThreshold;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\RuleRegistry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** Writes a compact project config and keeps local choices when refreshing it. */
final class InitCommand extends Command
{
    /** Explain the two most common project-specific edits. */
    private const FILE_HEADER = "# .gruff-php.yaml\n"
        . "# Add generated paths under paths.ignore. Rules inherit the installed defaults.\n"
        . "# After review, `gruff-php analyse --generate-baseline` records known findings.\n";

    /** A single-threshold override needs both fields when uncommented. */
    private const RULE_EXAMPLE = "# Uncomment to override the file length limit. Set threshold and severity together.\n"
        . "# rules:\n#     size.file-length:\n#         threshold: 800\n#         severity: warning\n";

    /**
     * How deep `Yaml::dump` expands maps and lists before collapsing them to inline `{}`/`[]`.
     * Set high so list values (like `allowedLiterals`) stay one-per-line and easy for users to hand-edit and diff.
     */
    private const YAML_INLINE_DEPTH = 10;

    /**
     * Indent width for the dumped YAML, matched to the existing project config files so a
     * regenerated document lines up with anything the user already committed.
     */
    private const YAML_INDENT = 4;

    /**
     * A configured command gate can be removed only when the command would use the same threshold without it.
     *
     * @var array<string, string>
     */
    private const DEFAULT_FAIL_ON = [
        'analyse' => 'advisory',
        'report' => 'none',
        'dashboard' => 'none',
    ];

    /**
     * Path globs seeded into `paths.ignore` for a fresh config.
     * Keeps agent harness files, generated reports, copied vendor code, and analyzer fixtures out of day-to-day scans.
     * Leaving `.github/**` out keeps workflow YAML eligible for text checks on new projects.
     *
     * @var list<string>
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
     * Declares the `init` command's name, description, and the flags a user can pass
     * (`--project-root` and `--force`) so Symfony can route the command and `--help` can list them.
     *
     * @return void - Nothing; the command definition is registered on this instance as a side effect.
     */
    protected function configure(): void
    {
        $this
            ->setName('init')
            ->setDescription('Write a compact .gruff-php.yaml that inherits rule defaults.')
            ->addOption('project-root', null, InputOption::VALUE_REQUIRED, 'Directory to write the config file in. Defaults to the current working directory.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Keep local overrides and list settings removed because they match current defaults.');
    }

    /**
     * Runs `gruff-php init`: validates the target directory, refuses to clobber an existing config unless `--force` is set,
     * writes the starter to `.gruff-php.yaml`, and prints the written path with next-step guidance.
     *
     * @param InputInterface  $input  - Console input supplying only --project-root and --force.
     * @param OutputInterface $output - Console output that receives the written path, next-step guidance, and any error.
     *
     * @return int - SUCCESS after writing; FAILURE for an unusable directory, a file conflict, invalid preserved settings, or a write error.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $projectRoot = $this->projectRoot($input, $output);
        // No usable target directory remains after an invalid --project-root or unreadable working directory; the error is already shown.
        if ($projectRoot === null) {
            return Command::FAILURE;
        }

        $targetPath  = $projectRoot . '/' . ConfigLoader::DEFAULT_CONFIG_FILE;
        $shouldForce = (bool)$input->getOption('force');

        $guardExitCode = $this->guardExistingConfig($projectRoot, $targetPath, $shouldForce, $output);
        // A config already exists here, or a legacy file would be shadowed, and --force was absent; stop with its verdict.
        if ($guardExitCode !== null) {
            return $guardExitCode;
        }

        $source = file_exists($targetPath) ? $targetPath : $projectRoot . '/' . ConfigLoader::LEGACY_DEFAULT_CONFIG_FILE;
        // A device or pipe cannot be safely read or replaced during regeneration.
        if (file_exists($source) && !is_file($source)) {
            $output->writeln('<error>Cannot regenerate a config that is not a regular file.</error>');

            return Command::FAILURE;
        }
        $removed = [];
        try {
            $contents = $this->starter($source, $removed);
        } catch (ParseException) {
            // Parser errors can include excerpts from the original file.
            $output->writeln('<error>Invalid YAML. Repair the existing file before regenerating it.</error>');

            return Command::FAILURE;
        } catch (ConfigException $exception) {
            $output->writeln(sprintf('<error>%s</error>', $exception->getMessage()));

            return Command::FAILURE;
        }

        // Report write failures (for example, a read-only project directory) clearly instead of printing a false success banner.
        if (file_put_contents($targetPath, $contents) === false) {
            $output->writeln(sprintf('<error>Unable to write %s.</error>', $targetPath));

            return Command::FAILURE;
        }

        if ($removed !== []) {
            $output->writeln('Removed settings matching current defaults: ' . implode(', ', $removed), OutputInterface::OUTPUT_RAW);
        }
        $output->writeln(sprintf('Wrote %s', $targetPath));
        $output->writeln('');
        $output->writeln('Next steps:');
        $output->writeln('  1. Edit paths.ignore for project-local generated files.');
        $output->writeln('  2. Run `gruff-php summary` to review the current finding mix.');
        $output->writeln('  3. Optional after review: `gruff-php analyse --generate-baseline` records current findings as known debt.');
        $output->writeln('     Use `gruff-php analyse --no-baseline` to audit without that baseline.');

        return Command::SUCCESS;
    }

    /**
     * Decides where the config file lands: an explicit `--project-root` wins, otherwise the
     * directory the user launched from. Runs first so every later path is anchored to one root.
     *
     * @param InputInterface  $input  - Console input; an explicit `--project-root` wins, else the current working directory is used.
     * @param OutputInterface $output - Console output used to report a missing directory or an undeterminable working directory.
     *
     * @return string|null - Directory to write into; null when the directory is missing or the cwd is unreadable, which aborts init.
     */
    private function projectRoot(InputInterface $input, OutputInterface $output): ?string
    {
        $explicit = $input->getOption('project-root');

        // Use --project-root when supplied so callers can initialize another repository without changing directories.
        if (is_string($explicit) && $explicit !== '') {
            // Stop immediately if the user typed a nonexistent or file path instead of a directory.
            if (!is_dir($explicit)) {
                $output->writeln(sprintf('<error>--project-root must be an existing directory: %s</error>', $explicit));

                return null;
            }

            return rtrim($explicit, '/');
        }

        $cwd = getcwd();

        // Fail clearly if the shell's working directory was deleted or cannot be read.
        if ($cwd === false) {
            $output->writeln('<error>Unable to determine current working directory.</error>');

            return null;
        }

        return $cwd;
    }

    /**
     * Refuses to overwrite the preferred config or shadow a legacy config unless `--force` is set.
     * Runs before rendering, while existing files are untouched.
     *
     * @param string          $projectRoot - Directory checked for a sibling legacy `.gruff.yaml`.
     * @param string          $targetPath  - Preferred config path checked before writing.
     * @param bool            $shouldForce - True bypasses both file guards; derived from `--force`.
     * @param OutputInterface $output      - Console output used to explain why init refused.
     *
     * @return int|null - FAILURE when a file blocks an unforced run; null when forced or neither file blocks writing.
     */
    private function guardExistingConfig(string $projectRoot, string $targetPath, bool $shouldForce, OutputInterface $output): ?int
    {
        // --force explicitly authorizes overwriting .gruff-php.yaml or writing alongside a legacy .gruff.yaml.
        if ($shouldForce) {
            return null;
        }

        // Refuse to clobber an existing .gruff-php.yaml unless the user asks for --force.
        if (is_file($targetPath)) {
            $output->writeln(sprintf(
                                 '<error>%s already exists. Pass --force to overwrite.</error>',
                                 ConfigLoader::DEFAULT_CONFIG_FILE,
                             ));

            return Command::FAILURE;
        }

        $legacyPath = $projectRoot . '/' . ConfigLoader::LEGACY_DEFAULT_CONFIG_FILE;
        // Writing `.gruff-php.yaml` would shadow the legacy config because the loader prefers the new filename.
        if (is_file($legacyPath)) {
            $output->writeln(sprintf(
                                 '<error>%s already exists; writing %s would silently switch analyse over to generated defaults. Remove or rename the legacy file, or pass --force to write the preferred config alongside it.</error>',
                                 ConfigLoader::LEGACY_DEFAULT_CONFIG_FILE,
                                 ConfigLoader::DEFAULT_CONFIG_FILE,
                             ));

            return Command::FAILURE;
        }

        return null;
    }

    /**
     * Refresh the document the scanner would select. A missing paths block on an
     * existing project means no local ignores, so only new projects get the seed.
     *
     * @param string       $source  - Preferred or legacy path in the destination project.
     * @param list<string> $removed - Receives the names of redundant settings.
     *
     * @return string - Starter YAML containing the project's overrides.
     */
    private function starter(string $source, array &$removed): string
    {
        $existing = is_file($source);
        $settings = $existing ? Yaml::parseFile($source, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE) : null;
        if ($settings !== null && (!is_array($settings) || ($settings !== [] && array_is_list($settings)))) {
            throw new ConfigException('Config root must be an object.');
        }
        $settings ??= [];
        if (!array_key_exists('schemaVersion', $settings)) {
            $settings = ['schemaVersion' => ConfigLoader::SCHEMA_VERSION] + $settings;
        }
        $registry = RuleRegistry::defaults();
        if ($existing) {
            (new ConfigLoader(dirname($source)))->loadDocument($source, $settings, $registry);
        }
        // A project override equal to a built-in value can still override its parent.
        if (!isset($settings['extends'])) {
            $settings['paths'] ??= ['ignore' => $existing ? [] : self::DEFAULT_IGNORED_PATHS];
            $allowlists = $settings['allowlists'] ?? [];
            if (!is_array($allowlists)) {
                throw new ConfigException('Config key "allowlists" must be a map.');
            }
            $allowlists['acceptedAbbreviations'] ??= AnalysisConfig::DEFAULT_ACCEPTED_ABBREVIATIONS;
            $settings['allowlists'] = $allowlists;
            $settings               = self::overrides($settings, self::defaults($registry), '', $removed);
        }

        $yaml = Yaml::dump($settings, self::YAML_INLINE_DEPTH, self::YAML_INDENT, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        $yaml = str_replace("\n    acceptedAbbreviations:", "\n    # Naming rules accept these short forms. Your list replaces the defaults.\n    acceptedAbbreviations:", $yaml);

        return self::FILE_HEADER . $yaml . (isset($settings['rules']) ? '' : self::RULE_EXAMPLE);
    }

    /**
     * Collect the values a project inherits without a configuration file.
     *
     * @param RuleRegistry $registry - Installed rules used by the config loader.
     *
     * @return array<string, mixed> - Settings that can be omitted from a standalone file.
     */
    private static function defaults(RuleRegistry $registry): array
    {
        $defaults = [
            'minimumPhpVersion' => AnalysisConfig::DEFAULT_MINIMUM_PHP_VERSION,
            'deepScanBudget' => AnalysisConfig::fromRegistry($registry)->deepScanBudget(),
            'failOn' => self::DEFAULT_FAIL_ON,
            'selection' => ['tiers' => [], 'pillars' => [], 'rules' => [], 'excludePillars' => [], 'excludeRules' => []],
            'sensitiveExclusions' => [],
        ];
        foreach ($registry->all() as $rule) {
            $definition                         = $rule->definition();
            $defaults['rules'][$definition->id] = self::buildRuleEntry($definition);
        }

        return $defaults;
    }

    /**
     * Drop matching fields, keeping lists and individual option values intact.
     * A severity and its limit form a single override in the loader.
     *
     * @param array<array-key, mixed> $settings - Settings explicitly present at this level.
     * @param array<array-key, mixed> $defaults - Corresponding inherited values.
     * @param string                  $prefix   - Parent keys for the removal notice, empty at the root.
     * @param list<string>            $removed  - Receives only key paths, never setting values.
     *
     * @return array<array-key, mixed> - Settings still needed after regeneration.
     */
    private static function overrides(array $settings, array $defaults, string $prefix, array &$removed): array
    {
        // Preserve both fields when either half of a threshold pair differs.
        if (isset($settings['threshold']) && ($settings['threshold'] !== ($defaults['threshold'] ?? null)
            || ($settings['severity'] ?? null) !== ($defaults['severity'] ?? null))) {
            unset($defaults['severity'], $defaults['threshold']);
        }
        foreach ($settings as $key => $value) {
            if (!array_key_exists($key, $defaults)) {
                continue;
            }
            $default = $defaults[$key];
            $path    = $prefix . $key;
            if (is_array($value) && is_array($default) && !array_is_list($value) && !str_ends_with($prefix, '.options.')) {
                $settings[$key] = self::overrides($value, $default, $path . '.', $removed);
                if ($settings[$key] === []) {
                    unset($settings[$key]);
                }
                continue;
            }
            if ($value !== $default) {
                continue;
            }
            unset($settings[$key]);
            $removed[] = $path;
        }

        return $settings;
    }

    /**
     * Map registry defaults to the keys a previous starter could have written.
     *
     * @param RuleDefinition $ruleDefinition - Rule definition to serialise.
     *
     * @return array<string, mixed> - Defaults with `enabled`; threshold, severity, thresholds, and options appear only when defined.
     */
    private static function buildRuleEntry(RuleDefinition $ruleDefinition): array
    {
        $ruleEntry = ['enabled' => $ruleDefinition->isEnabledByDefault, 'excludeFromScore' => false];

        // The loader requires a single limit and its severity to change together.
        if ($ruleDefinition->severityThreshold instanceof SeverityThreshold) {
            $ruleEntry['threshold'] = $ruleDefinition->severityThreshold->threshold;
            $ruleEntry['severity']  = $ruleDefinition->severityThreshold->severity->value;
        }

        // Tiered limits can be overridden independently.
        if ($ruleDefinition->defaultThresholds !== []) {
            $ruleEntry['thresholds'] = $ruleDefinition->defaultThresholds;
        }

        // Only declared options have defaults to compare.
        if ($ruleDefinition->defaultOptions !== []) {
            $ruleEntry['options'] = $ruleDefinition->defaultOptions;
        }

        return $ruleEntry;
    }
}

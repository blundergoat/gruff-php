<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use JsonException;
use Symfony\Component\Process\Process;

/**
 * Checks how rule selection, diff scope and comparisons with a baseline affect gruff.hook.v2 findings.
 * Invalid comparison inputs must produce a diagnostic before the hook can report a clean run.
 */
final class HookCliFilteringTest extends CliTestCase
{
    /**
     * Verify an unsupported selector or missing revision never falls back to a full scan.
     *
     * @return void - Asserts one fatal diagnostic and no findings per refused request.
     * @throws JsonException - When the hook output cannot be decoded.
     */
    public function testSizeCrossingRequiresComparableGitBase(): void
    {
        $tempDir = $this->tempDir();
        try {
            // Only the last request has valid options. It fails when Git tries to resolve HEAD in the temporary directory.
            foreach ([
                [],
                ['--diff', 'staged'],
                ['--diff', 'HEAD..HEAD'],
                ['--diff', 'HEAD...HEAD'],
                ['--diff', 'HEAD^!'],
                ['--diff', 'HEAD^@'],
                ['--diff', 'HEAD^-'],
                ['--diff', 'HEAD^-1'],
                ['--diff', 'HEAD^-12'],
                ['--diff', '-'],
                ['--diff', 'staged', '--diff', 'HEAD'],
                ['--diff=HEAD', '--diff=staged'],
                ['--diff', 'HEAD', '--baseline', 'missing.json'],
                ['--diff', 'HEAD'],
            ] as $options) {
                [$process, $report] = $this->runHook($tempDir, ['hook', '--report-size-crossings', ...$options]);
                self::assertSame(2, $process->getExitCode());
                self::assertSame([], $report['findings'] ?? null);
                $diagnostics = $report['diagnostics'] ?? null;
                self::assertIsArray($diagnostics);
                self::assertCount(1, $diagnostics);
                self::assertIsArray($diagnostics[0]);
                self::assertSame($options === ['--diff', 'HEAD'] ? 'changed-region' : 'usage-error', $diagnostics[0]['type']);
                self::assertSame('fatal', $diagnostics[0]['severity']);
            }
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify that same-named functions pair up by position, and only while the file holds as many of them as before.
     * Real growth appears once, even above a longer namesake, and so does a short function that becomes too long beside one.
     * Adding or deleting a short namesake reports nothing.
     *
     * @return void - Asserts the number of size findings for each edit.
     * @throws JsonException - When the hook output cannot be decoded.
     */
    public function testSizeCrossingPairsSameNamedFunctionsByCount(): void
    {
        $project = $this->tempDir();
        // Each entry is the length of one function called grow. PHP allows the repeated name inside separate conditions.
        $source = static function (int ...$lengths): string {
            $code = "<?php\n";
            foreach ($lengths as $lines) {
                $code .= "if (PHP_OS === 'x') {\n    function grow(int \$value): int\n    {\n"
                    . str_repeat("        \$value++;\n", $lines - 4) . "        return \$value;\n    }\n}\n";
            }

            return $code;
        };

        try {
            file_put_contents($project . '/growth.php', $source(6, 110, 160));
            $this->runGit($project, 'init', '-q');
            $this->runGit($project, 'add', 'growth.php');
            $this->commit($project, 'three functions named grow');
            foreach ([[[6, 155, 160], 1], [[160, 110, 161], 1], [[7, 110, 160], 0], [[110, 160], 0], [[6, 6, 110, 160], 0]] as [$lengths, $expected]) {
                file_put_contents($project . '/growth.php', $source(...$lengths));
                [, $report] = $this->runHook($project, ['hook', '--no-config', '--report-size-crossings', '--diff', 'HEAD', 'growth.php']);
                $sizes = array_keys($this->ruleIds($this->findingRows($report)), 'size.method-length', true);
                self::assertCount($expected, $sizes, implode(', ', $lengths));
            }
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify that a conflicted file is checked whole with `--diff unstaged` and refused by name with `--diff staged`.
     * A file resolved by hand stays conflicted until `git add`, even when its text equals one side of the merge.
     *
     * @return void - Asserts both modes on `analyse` and `hook` for two hand-made resolutions.
     * @throws JsonException - When the command output cannot be decoded.
     */
    public function testConflictedFileIsCheckedWholeOrRefusedByName(): void
    {
        $project = $this->tempDir();
        $source  = static fn(string $side): string => "<?php\n\nfunction show(string \$input): void\n{\n    echo \$input;\n}\n\n// {$side}\n";

        try {
            $this->runGit($project, 'init', '-q', '-b', 'ours');
            $commitSide = function (string $side) use ($project, $source): void {
                file_put_contents($project . '/App.php', $source($side));
                $this->runGit($project, 'add', 'App.php');
                $this->commit($project, $side);
            };
            $commitSide('base');
            $this->runGit($project, 'checkout', '-q', '-b', 'theirs');
            $commitSide('theirs');
            $this->runGit($project, 'checkout', '-q', 'ours');
            $commitSide('ours');
            $this->mergeWithConflict($project, 'App.php');

            foreach (['ours', 'both'] as $side) {
                file_put_contents($project . '/App.php', $source($side));
                foreach ([['analyse', '--format', 'json', '--fail-on', 'none'], ['hook']] as $command) {
                    [$unstaged, $checked] = $this->runHook($project, [...$command, '--no-config', '--diff=unstaged', '.']);
                    self::assertNotSame(2, $unstaged->getExitCode(), $unstaged->getErrorOutput());
                    self::assertSame([], $checked['diagnostics'] ?? null, $side);
                    [$staged, $refused] = $this->runHook($project, [...$command, '--no-config', '--diff=staged', '.']);
                    self::assertSame(2, $staged->getExitCode());
                    self::assertSame([], $refused['findings'] ?? null);
                    self::assertStringContainsString('while merge conflicts remain in App.php;', $staged->getOutput());
                    // The hook compares with HEAD, so only a full analysis repeats a finding both sides already had.
                    if ($command[0] === 'analyse') {
                        self::assertContains('docs.missing-phpdoc', $this->ruleIds($this->findingRows($checked)));
                    }
                }
            }
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify that `--diff unstaged` checks a file that one side of a merge changed and the other deleted, also from a subfolder.
     * Git prints no patch for such a file, only its name.
     *
     * @return void - Asserts that `analyse` and `hook` report the file's finding.
     * @throws JsonException - When the command output cannot be decoded.
     */
    public function testFileDeletedOnOneSideOfAMergeIsChecked(): void
    {
        $project = $this->tempDir();
        $file    = $project . '/pkg/Late.php';

        try {
            mkdir($project . '/pkg');
            $this->runGit($project, 'init', '-q', '-b', 'ours');
            foreach (['base' => 1, 'theirs' => 2] as $side => $value) {
                file_put_contents($file, "<?php\n\nfunction late(): int\n{\n    return {$value};\n}\n");
                $this->runGit($project, 'add', '.');
                $this->commit($project, $side);
                $this->runGit($project, 'checkout', '-q', ...($side === 'base' ? ['-b', 'theirs'] : ['ours']));
            }
            $this->runGit($project, 'rm', '-q', 'pkg/Late.php');
            $this->commit($project, 'ours');
            $this->mergeWithConflict($project, 'pkg/Late.php');

            foreach ([['analyse', '--format', 'json', '--fail-on', 'none'], ['hook']] as $command) {
                [, $report] = $this->runHook($project . '/pkg', [...$command, '--no-config', '--diff=unstaged', '.']);
                self::assertContains('docs.missing-phpdoc', $this->ruleIds($this->findingRows($report)), $command[0]);
            }
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Verify that a piped patch reports the length of a file it adds or renames, and still hides it for an ordinary edit.
     *
     * @return void - Asserts whether size.file-length appears for each kind of patch.
     * @throws JsonException - When the hook output cannot be decoded.
     */
    public function testPipedPatchReportsTheLengthOfAnIntroducedFile(): void
    {
        $project = $this->tempDir();
        $lines   = "<?php\n" . str_repeat("\$value = 1;\n", 1205);
        $added   = "diff --git a/Long.php b/Long.php\nnew file mode 100644\n--- /dev/null\n+++ b/Long.php\n@@ -0,0 +1,1206 @@\n+"
            . str_replace("\n", "\n+", rtrim($lines)) . "\n";
        $renamed = "diff --git a/Old.php b/Long.php\nsimilarity index 100%%\nrename from Old.php\nrename to Long.php\n";
        $edit    = "--- a/%s\n+++ b/Long.php\n@@ -3 +3 @@\n-\$value = 2;\n+\$value = 1;\n";

        try {
            file_put_contents($project . '/Long.php', $lines);
            foreach ([
                'added'              => [$added, true],
                'renamed'            => [sprintf($renamed), true],
                'renamed and edited' => [str_replace('100%', '99%', sprintf($renamed)) . sprintf($edit, 'Old.php'), true],
                'edited'             => ["diff --git a/Long.php b/Long.php\n" . sprintf($edit, 'Long.php'), false],
            ] as $name => [$patch, $isReported]) {
                [$process, $report] = $this->runHook($project, ['hook', '--no-config', '--diff=-', '.'], $patch);
                self::assertNotSame(2, $process->getExitCode(), $name . ': ' . $process->getOutput());
                self::assertSame($isReported, in_array('size.file-length', $this->ruleIds($this->findingRows($report)), true), $name);
            }
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Run Git in a temporary project and require it to succeed.
     *
     * @param string $cwd - Directory in which Git runs.
     * @param string ...$args - Arguments after the git executable.
     *
     * @return void - Asserts exit 0, using stderr as the failure message.
     */
    private function runGit(string $cwd, string ...$args): void
    {
        $process = new Process(['git', ...$args], $cwd);
        self::assertSame(0, $process->run(), $process->getErrorOutput());
    }

    /**
     * Require the expected unmerged file before the fixture runs Gruff.
     *
     * @param string $cwd - Temporary repository with divergent branches.
     * @param string $path - File the two branches changed incompatibly.
     * @return void - Asserts a merge conflict on the named file.
     */
    private function mergeWithConflict(string $cwd, string $path): void
    {
        $merge = new Process(['git', '-c', 'user.name=Gruff Test', '-c', 'user.email=gruff@example.test', 'merge', '-q', 'theirs'], $cwd);
        self::assertSame(1, $merge->run(), $merge->getErrorOutput());
        $unmerged = new Process(['git', 'diff', '--name-only', '--diff-filter=U'], $cwd);
        self::assertSame(0, $unmerged->run(), $unmerged->getErrorOutput());
        self::assertSame($path, trim($unmerged->getOutput()), $merge->getErrorOutput());
    }

    /**
     * Record the staged files with a fixed author, so the test needs no Git configuration.
     *
     * @param string $cwd - Repository to record in.
     * @param string $message - Commit message.
     *
     * @return void - Asserts that Git accepted the commit.
     */
    private function commit(string $cwd, string $message): void
    {
        $this->runGit($cwd, '-c', 'user.name=Gruff Test', '-c', 'user.email=gruff@example.test', 'commit', '-q', '-m', $message);
    }

    /**
     * Verify that an explicit hook rule replaces the configured pillar selection.
     * Retaining both selections would also run the configured pillar's rules.
     *
     * @return void - Asserts that only waste.empty-method findings remain.
     * @throws JsonException - When the hook output cannot be decoded as JSON.
     */
    public function testHookIncludeRuleNarrowsPastConfiguredPillar(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/gruff-test.yaml', <<<'YAML'
schemaVersion: gruff-php.config.v0.1
selection:
    pillars:
        - size
rules:
    size.file-length:
        threshold: 3
        severity: error
YAML);
            file_put_contents($tempDir . '/Example.php', $this->fileAndSymbolSource());

            [, $report] = $this->runHook($tempDir, [
                'hook',
                'Example.php',
                '--config',
                'gruff-test.yaml',
                '--include-rule',
                'waste.empty-method',
                '--format',
                'json',
            ]);

            $ruleIds = $this->ruleIds($this->findingRows($report));
            self::assertNotContains('size.file-length', $ruleIds);
            self::assertSame(['waste.empty-method'], array_values(array_unique($ruleIds)));
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify unknown hook rule filters return an in-band error instead of running zero rules.
     *
     * @return void - Asserts exit code 2, an unknown-rule schema error, and no findings for both filters.
     * @throws JsonException - When the hook output cannot be decoded as JSON.
     */
    public function testHookRejectsUnknownExecutionRuleFilters(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/Example.php', $this->fileAndSymbolSource());

            foreach (['--include-rule', '--exclude-rule'] as $option) {
                [$process, $report] = $this->runHook($tempDir, [
                    'hook',
                    'Example.php',
                    '--no-config',
                    $option,
                    'docs.missing-public-phpdox',
                    '--format',
                    'json',
                ]);

                self::assertSame(2, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

                $config = $report['config'] ?? null;
                self::assertIsArray($config, sprintf('Expected config payload for %s.', $option));
                self::assertFalse($config['schemaOk'] ?? true, sprintf('Expected schema failure for %s.', $option));
                self::assertSame(
                    sprintf('Unknown rule id "docs.missing-public-phpdox" for %s.', $option),
                    is_array($config['error'] ?? null) ? ($config['error']['message'] ?? null) : null,
                    sprintf('Expected unknown-rule message for %s.', $option),
                );
                self::assertSame([], $this->findingRows($report), sprintf('Expected no findings for %s.', $option));
            }
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Verify that a baseline covering one occurrence leaves one duplicate finding visible.
     * The duplicate findings share a stable identity, so baseline matching must preserve their counts.
     *
     * @return void - Asserts a shared identity, one remaining finding, and an applied baseline.
     * @throws JsonException - When the hook output cannot be decoded as JSON.
     */
    public function testHookDisambiguatesDuplicateLineFindingsForNewOnly(): void
    {
        $tempDir = $this->tempDir();

        try {
            file_put_contents($tempDir . '/gruff-test.yaml', <<<'YAML'
schemaVersion: gruff-php.config.v0.1
selection:
    rules:
        - security.error-suppression
YAML);
            file_put_contents($tempDir . '/E.php', $this->singleSuppressionSource());

            [, $baselineReport] = $this->runHook($tempDir, [
                'hook',
                'E.php',
                '--config',
                'gruff-test.yaml',
                '--format',
                'json',
            ]);
            $this->generateBaseline($tempDir, 'gruff-test.yaml', 'baseline.json');
            self::assertCount(1, $this->findingRows($baselineReport));

            file_put_contents($tempDir . '/E.php', $this->doubleSuppressionSource());
            [, $fullReport] = $this->runHook($tempDir, [
                'hook',
                'E.php',
                '--config',
                'gruff-test.yaml',
                '--format',
                'json',
            ]);
            $fullRows = $this->findingRows($fullReport);
            self::assertCount(2, $fullRows);
            // Baseline v3 matches duplicates by count rather than by naming each one separately: two findings on one
            // declaration share an identity, and a baseline recording one occurrence leaves exactly one of them new.
            self::assertSame($fullRows[0]['stableIdentity'] ?? null, $fullRows[1]['stableIdentity'] ?? null);

            [, $filteredReport] = $this->runHook($tempDir, [
                'hook',
                'E.php',
                '--config',
                'gruff-test.yaml',
                '--baseline',
                'baseline.json',
                '--format',
                'json',
            ]);
            self::assertCount(1, $this->findingRows($filteredReport));
            // A baseline match is reviewed debt, not a changed-region drop, so the run block is what records it.
            self::assertTrue($this->runBaselineBlock($filteredReport)['applied'] ?? false);
        } finally {
            $this->removeDir($tempDir);
        }
    }

    /**
     * Read the applied-baseline block a v2 hook payload reports, so a test can assert what classified the run.
     *
     * @param array<string, mixed> $report - Decoded hook report.
     *
     * @return array<string, mixed> - The run.baseline array; missing or non-array blocks fail assertions, and fields are not validated.
     */
    private function runBaselineBlock(array $report): array
    {
        $runAudit = $report['run'] ?? null;
        self::assertIsArray($runAudit);
        $baseline = $runAudit['baseline'] ?? null;
        self::assertIsArray($baseline);

        /** @var array<string, mixed> $baseline - Decoded JSON object, asserted as an array above. */
        return $baseline;
    }

    /**
     * Run the gruff CLI hook command.
     *
     * @param string       $cwd  - Directory in which the command resolves project files.
     * @param list<string> $args - CLI argv after the binary.
     * @param string|null  $patch - Unified diff to pipe into the command, or null to leave stdin alone.
     *
     * @return array{0: Process, 1: array<string, mixed>} - Completed command process and its decoded JSON output.
     * @throws JsonException - When the command output cannot be decoded as JSON.
     */
    private function runHook(string $cwd, array $args, ?string $patch = null): array
    {
        $process = new Process(array_merge([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php'], $args), $cwd);
        $process->setInput($patch);
        $process->run();

        return [$process, $this->decodeJsonOutput($process)];
    }

    /**
     * Read the report's findings array after asserting only its outer array shape.
     *
     * @param array<string, mixed> $report - Hook payload whose findings field is asserted.
     *
     * @return list<array<string, mixed>> - Rows read from the report's findings field after its array assertion.
     */
    private function findingRows(array $report): array
    {
        $findings = $report['findings'] ?? null;
        self::assertIsArray($findings);

        /** @var list<array<string, mixed>> $findings - Decoded JSON finding rows, asserted as an array above. */
        return $findings;
    }

    /**
     * Extract rule ids from finding rows.
     *
     * @param list<array<string, mixed>> $findings - Rows whose ruleId fields are extracted.
     *
     * @return list<string> - Rule IDs in row order, with empty strings for missing or non-string IDs.
     */
    private function ruleIds(array $findings): array
    {
        return array_map(
            static fn(array $finding): string => is_string($finding['ruleId'] ?? null) ? $finding['ruleId'] : '',
            $findings,
        );
    }

    /**
     * Generate a baseline through analyse so hook tests use the public baseline-writing path.
     *
     * @param string $cwd          - Project directory the baseline is generated in.
     * @param string $configFile   - Config the generating scan runs under, so the baseline covers the same rules.
     * @param string $baselineFile - Project-relative destination for the generated baseline.
     *
     * @return void - Asserts that the generating scan wrote the requested baseline file.
     */
    private function generateBaseline(string $cwd, string $configFile, string $baselineFile): void
    {
        $process = new Process([
            PHP_BINARY,
            self::PROJECT_ROOT . '/bin/gruff-php',
            'analyse',
            '.',
            '--config',
            $configFile,
            '--generate-baseline',
            $baselineFile,
        ], $cwd);
        $process->run();

        // Findings can cause a nonzero exit after generation succeeds, so check the file directly.
        self::assertFileExists($cwd . '/' . $baselineFile, $process->getErrorOutput());
    }

    /**
     * PHP fixture with two empty methods, used to test configured pillar and explicit rule selection.
     *
     * @return string - Fixture text written to Example.php for the rule-selection tests.
     */
    private function fileAndSymbolSource(): string
    {
        return <<<'PHP'
<?php

final class Example
{
    public function ok(): void
    {
    }

    public function empty(): void
    {
    }
}
PHP;
    }

    /**
     * Source with one error-suppression operator.
     *
     * @return string - Fixture text written to E.php before generating the baseline.
     */
    private function singleSuppressionSource(): string
    {
        return <<<'PHP'
<?php

function reader(): void
{
    $first = @file_get_contents('a');
}
PHP;
    }

    /**
     * Verify `hook <dir> --diff -` skips parsing unrelated syntax-broken files when a diff selects nothing under `<dir>`.
     *
     * @return void - Asserts fatal parse on unscoped `hook pkg`, clean exit 0 on zero-match patches, and exit 2 on malformed input.
     */
    public function testHookDirectoryDiffStdinSkipsBrokenFileWhenDiffSelectsNothing(): void
    {
        $project = $this->tempDir();

        try {
            mkdir($project . '/pkg', 0o777, true);
            mkdir($project . '/other', 0o777, true);
            file_put_contents($project . '/pkg/Clean.php', "<?php\n\ndeclare(strict_types=1);\n");
            file_put_contents($project . '/pkg/Broken.php', "<?php\nfunction broken( {\n");
            file_put_contents($project . '/other/Outside.php', "<?php\n\ndeclare(strict_types=1);\n");

            // Confirm unscoped `hook pkg` fails with a fatal parse diagnostic so zero-match skips are not vacuous.
            $unscoped = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'hook', '--no-config', '--format', 'json', 'pkg'], $project);
            $unscoped->run();
            self::assertSame(2, $unscoped->getExitCode(), $unscoped->getErrorOutput());
            $unscopedPayload = $this->decodeJsonOutput($unscoped);
            self::assertNotEmpty($unscopedPayload['diagnostics'] ?? []);

            $deletionPatch = "diff --git a/pkg/Removed.php b/pkg/Removed.php\ndeleted file mode 100644\n--- a/pkg/Removed.php\n+++ /dev/null\n@@ -1 +0,0 @@\n-<?php\n";
            $outsidePatch  = "diff --git a/other/Outside.php b/other/Outside.php\n--- a/other/Outside.php\n+++ b/other/Outside.php\n@@ -1 +1 @@\n-<?php\n+<?php\n";

            foreach (['', $deletionPatch, $outsidePatch] as $patch) {
                $process = new Process([
                    PHP_BINARY,
                    self::PROJECT_ROOT . '/bin/gruff-php',
                    'hook',
                    '--no-config',
                    '--diff',
                    '-',
                    '--format',
                    'json',
                    '--fail-on-diagnostics',
                    'pkg',
                ], $project);
                $process->setInput($patch);
                $process->run();

                self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
                $payload = $this->decodeJsonOutput($process);
                $run     = $payload['run'] ?? null;
                self::assertIsArray($run);
                self::assertSame(0, $run['analysedFiles'] ?? null);
                self::assertSame([], $payload['findings'] ?? null);
                self::assertSame([], $payload['diagnostics'] ?? null);
            }

            // Malformed stdin input must still fail closed with exit 2 and a fatal changed-region diagnostic.
            $malformed = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'hook', '--no-config', '--diff', '-', '--format', 'json', 'pkg'], $project);
            $malformed->setInput("upstream patch unavailable\n");
            $malformed->run();
            self::assertSame(2, $malformed->getExitCode(), $malformed->getErrorOutput());
            $malformedPayload = $this->decodeJsonOutput($malformed);
            self::assertSame([], $malformedPayload['findings'] ?? null);
            $diagnostics = $malformedPayload['diagnostics'] ?? null;
            self::assertIsArray($diagnostics);
            $firstDiagnostic = $diagnostics[0] ?? null;
            self::assertIsArray($firstDiagnostic);
            self::assertSame('changed-region', $firstDiagnostic['type'] ?? null);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * A patch narrows directory scans in hook and analyse without turning ignored files into explicit operands.
     *
     * @return void - Checks vendor and Git exclusions, plus a fatal missing-path error from hook even with an empty patch.
     */
    public function testHookDiffHonoursDirectoryIgnoresAndMissingOperandDiagnostics(): void
    {
        $project = $this->tempDir();

        try {
            mkdir($project . '/vendor', 0o777, true);
            file_put_contents($project . '/.gitignore', "vendor/\n");
            file_put_contents($project . '/vendor/autoload.php', "<?php\nfunction bad(\$x) { eval(\$x); }\n");

            $vendorPatch = "diff --git a/vendor/autoload.php b/vendor/autoload.php\n--- a/vendor/autoload.php\n+++ b/vendor/autoload.php\n@@ -1,2 +1,2 @@\n <?php\n-function bad(\$x) { eval(\$x); }\n+function bad(\$x) { eval(\$x); }\n";
            $vendorRun = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'hook', '--no-config', '--diff', '-', '--format', 'json', '.'], $project);
            $vendorRun->setInput($vendorPatch);
            $vendorRun->run();
            self::assertSame(0, $vendorRun->getExitCode(), $vendorRun->getErrorOutput());
            $vendorPayload = $this->decodeJsonOutput($vendorRun);
            $vendorRunInfo = $vendorPayload['run'] ?? null;
            self::assertIsArray($vendorRunInfo);
            self::assertSame(0, $vendorRunInfo['analysedFiles'] ?? null);
            self::assertSame([], $vendorPayload['findings'] ?? null);

            // `analyse . --diff -` in a Git repo must keep .gitignore-ignored files excluded instead of promoting them to explicit operands.
            (new Process(['git', 'init', '-q'], $project))->mustRun();
            mkdir($project . '/ignored-only', 0o777, true);
            file_put_contents($project . '/.gitignore', "vendor/\nignored-only/\n");
            file_put_contents($project . '/ignored-only/bad.php', "<?php\nfunction bad(\$x) { eval(\$x); }\n");
            $ignoredPatch = "diff --git a/ignored-only/bad.php b/ignored-only/bad.php\n--- a/ignored-only/bad.php\n+++ b/ignored-only/bad.php\n@@ -1,2 +1,2 @@\n <?php\n-function bad(\$x) { eval(\$x); }\n+function bad(\$x) { eval(\$x); }\n";
            $analyseIgnored = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', '--no-config', '--diff', '-', '--format', 'json', '.'], $project);
            $analyseIgnored->setInput($ignoredPatch);
            $analyseIgnored->run();
            self::assertSame(0, $analyseIgnored->getExitCode(), $analyseIgnored->getErrorOutput());
            $analysePayload = $this->decodeJsonOutput($analyseIgnored);
            self::assertSame(0, $this->decodedJsonObjectAt($analysePayload, 'paths')['analysedFiles']);
            self::assertSame([], $analysePayload['findings'] ?? null);

            $missingRun = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'hook', '--no-config', '--diff', '-', '--format', 'json', 'missing-file.php'], $project);
            $missingRun->setInput('');
            $missingRun->run();
            self::assertSame(2, $missingRun->getExitCode(), $missingRun->getErrorOutput());
            $missingPayload = $this->decodeJsonOutput($missingRun);
            $missingDiags = $missingPayload['diagnostics'] ?? null;
            self::assertIsArray($missingDiags);
            $firstDiag = $missingDiags[0] ?? null;
            self::assertIsArray($firstDiag);
            self::assertSame('missing-path', $firstDiag['type'] ?? null);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Source with two error-suppression operators sharing one message.
     *
     * @return string - Fixture text written to E.php after the single-finding baseline is recorded.
     */
    private function doubleSuppressionSource(): string
    {
        return <<<'PHP'
<?php

function reader(): void
{
    $first  = @file_get_contents('a');
    $second = @file_get_contents('b');
}
PHP;
    }
}

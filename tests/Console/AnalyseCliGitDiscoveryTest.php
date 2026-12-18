<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use JsonException;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

/**
 * Checks which files analyse selects in a Git repository when PHP limits subprocess support.
 * The scan must include the untracked skill and explain why Git excluded the requested directory.
 */
final class AnalyseCliGitDiscoveryTest extends CliTestCase
{
    /** Four tracked files and one untracked skill file. */
    private const EXPECTED_VISIBLE_FILE_COUNT = 5;

    /**
     * Reject ambiguous names before a literal backslash can merge two different files.
     *
     * @param bool $useGit - Exercise the Git listing when true and directory walking otherwise.
     *
     * @return void - Asserts a fatal refusal with an empty scanned list.
     * @throws JsonException - When the refusal is not valid JSON.
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testNonportableSourcesRefuseTheScan(bool $useGit): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('These filenames require POSIX semantics.');
        }
        if ($useGit) {
            $this->requireGit();
        }
        foreach (['a:b.php', 'dir\\name.php'] as $name) {
            $project = $this->tempDir();
            try {
                if ($useGit) {
                    $this->runGit($project, ['init', '-q']);
                }
                self::assertTrue(mkdir($project . '/dir'));
                self::assertNotFalse(file_put_contents($project . '/dir/name.php', '<?php'));
                self::assertNotFalse(file_put_contents($project . '/' . $name, '<?php'));
                $args = [PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', 'analyse', '--no-config', '--format', 'json', '.'];
                $process = new Process($args, $project);
                $process->run();
                self::assertSame(2, $process->getExitCode(), $process->getErrorOutput());
                $report = $this->decodeJsonOutput($process);
                self::assertSame([], $this->decodedJsonObjectAt($report, 'paths', 'extensions', 'php', 'paths')['scanned'] ?? null);
                $score = $this->decodedJsonObjectAt($report, 'score');
                self::assertSame(0, $score['evaluatedFiles'] ?? null);
                self::assertSame([], $score['scoredPillars'] ?? null);
            } finally {
                $this->removeDir($project);
            }
        }
    }

    /**
     * Exercise the same Git listing and ignore lookup with and without Symfony Process.
     *
     * @param list<string> $phpArgs - PHP startup options for the scan.
     *
     * @return void - Checks the visible files and the rule for an explicitly requested ignored directory.
     * @throws JsonException - If decoding the CLI JSON report fails.
     */
    #[TestWith([[]])]
    #[TestWith([['-d', 'disable_functions=stream_select']])]
    #[TestWith([['-d', 'disable_functions=stream_set_blocking']])]
    #[TestWith([['-d', 'disable_functions=proc_close']])]
    public function testAnalyseCommandUsesGitVisibleFilesForDefaultDiscovery(array $phpArgs): void
    {
        $this->requireGit();

        $project = $this->tempDir();

        try {
            $this->runGit($project, ['init', '-q']);
            $this->writeProjectFile($project, '.gitignore', "*.local.json\nignored/\n");
            // Scanning this ignored file by mistake would produce a parse error and change the exit code.
            $this->writeProjectFile($project, 'ignored/Broken.php', "<?php function broken( {\n");
            $this->writeProjectFile($project, '.agents/skills/goat/SKILL.md', "# Skill\n");
            $this->writeProjectFile($project, '.codex/config.toml', "model = \"gpt\"\n");
            $this->writeProjectFile($project, '.github/workflows/ci.yml', "name: ci\n");
            $this->writeProjectFile($project, '.codex/state.local.json', "{\"local\":true}\n");
            $this->writeProjectFile($project, 'src/App.php', "<?php\n");
            $this->runGit($project, [
                'add',
                '.gitignore',
                '.codex/config.toml',
                '.github/workflows/ci.yml',
                'src/App.php',
            ]);

            $process = new Process([
                PHP_BINARY,
                ...$phpArgs,
                self::PROJECT_ROOT . '/bin/gruff-php',
                'analyse',
                '.',
                'ignored',
                '--no-config',
                '--no-baseline',
                '--format',
                'json',
                '--fail-on',
                'none',
            ], $project);
            $process->run();

            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            self::assertSame('', $process->getErrorOutput());
            $report  = $this->decodeJsonOutput($process);
            $summary = $report['summary'] ?? null;
            self::assertIsArray($summary);
            self::assertSame(self::EXPECTED_VISIBLE_FILE_COUNT, $summary['discoveredFiles'] ?? null);
            self::assertSame(
                [['path' => 'ignored', 'reason' => 'gitignored', 'source' => 'gitignore', 'pattern' => 'ignored/']],
                $this->decodedJsonObjectAt($report, 'paths')['details'],
            );
            $findings = $report['findings'] ?? null;
            self::assertIsArray($findings);
            foreach ($findings as $index => $finding) {
                self::assertIsArray($finding, "finding #{$index} must be an array");
                self::assertNotSame(
                    '.codex/state.local.json',
                    $finding['file'] ?? null,
                    "finding #{$index} unexpectedly references the git-ignored state file",
                );
            }
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Require the git executable for Git-backed CLI tests.
     *
     * @return void - Skips the test when git --version exits unsuccessfully.
     */
    private function requireGit(): void
    {
        $process = new Process(['git', '--version']);
        $process->run();

        if (!$process->isSuccessful()) {
            self::markTestSkipped('git is not available.');
        }
    }

    /**
     * Run a git command in a temporary project.
     *
     * @param string       $project - Temporary project root used as the Git working directory.
     * @param list<string> $args    - Git subcommand and options appended to the invocation.
     *
     * @return void - Asserts that the Git command exits successfully.
     */
    private function runGit(string $project, array $args): void
    {
        $process = new Process(array_merge(['git'], $args), $project);
        $process->run();

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    }

    /**
     * Write a temporary project file, creating parent directories as needed.
     *
     * @param string $project  - Temporary project root that receives the file.
     * @param string $path     - Project-relative path.
     * @param string $contents - Fixture content written to the resolved project path.
     *
     * @return void - Writes fixture contents after asserting any required directory creation succeeds.
     */
    private function writeProjectFile(string $project, string $path, string $contents): void
    {
        $absolutePath = $project . '/' . $path;
        $directory    = dirname($absolutePath);

        if (!is_dir($directory)) {
            self::assertTrue(mkdir($directory, 0777, true));
        }

        file_put_contents($absolutePath, $contents);
    }
}

<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Command;

use GruffPhp\Cli\Dashboard\DashboardPageRenderer;
use GruffPhp\Cli\Dashboard\DashboardRequestContext;
use GruffPhp\Cli\Dashboard\DashboardScanRunner;
use GruffPhp\Cli\Dashboard\DashboardStateFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Process\Process;

/**
 * Covers dashboard scan caching using temporary projects and stub scanner scripts.
 *
 * Checks source edits, config and baseline changes, and requests that bypass the cache.
 * Also checks error text for invalid project roots, empty output, and timeouts.
 */
final class DashboardScanRunnerTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    /**
     * Remove temporary projects created by tests.
     *
     * @return void - Removes project directories registered by projectDir().
     */
    protected function tearDown(): void
    {
        // Drop temporary projects after each case so later scans cannot reuse their state.
        foreach ($this->tempDirs as $tempDir) {
            $this->removeDir($tempDir);
        }
    }

    /**
     * @param string $function - PHP function unavailable to the dashboard server.
     *
     * @return void - Checks that the error panel explains the restriction and the same runner handles another request.
     */
    #[TestWith(['proc_open'])]
    #[TestWith(['proc_get_status'])]
    #[TestWith(['proc_close'])]
    #[TestWith(['stream_select'])]
    #[TestWith(['stream_set_blocking'])]
    public function testRestrictedPhpReturnsAnErrorPanelWithoutStartingTheScan(string $function): void
    {
        $project = $this->projectDir();
        $binary  = $this->fakeGruffBinary('counter');
        try {
            $probe = <<<'PHP'
                use GruffPhp\Cli\Dashboard\DashboardCommand;
                use GruffPhp\Cli\Dashboard\{DashboardPageRenderer, DashboardRequestContext, DashboardScanRunner, DashboardStateFactory};
                use Symfony\Component\Console\Input\ArrayInput;
                require 'vendor/autoload.php';
                $input = new ArrayInput([], (new DashboardCommand())->getDefinition());
                $context = new DashboardRequestContext($input, $argv[1], $argv[1], 5.0, '127.0.0.1', 8765);
                $runner = new DashboardScanRunner($argv[2], new DashboardStateFactory(), new DashboardPageRenderer());
                echo $runner->scanHtml($context, ['paths' => 'src']);
                fwrite(STDERR, $runner->scanHtml($context, ['project' => $argv[1] . '/missing']));
                PHP;
            $process = new Process([PHP_BINARY, '-d', 'disable_functions=' . $function, '-r', $probe, $project, $binary], dirname(__DIR__, 2));
            $process->mustRun();
            self::assertStringContainsString($function, $process->getOutput());
            self::assertStringContainsString('Exit code: 2', $process->getOutput());
            self::assertStringContainsString('Project root is not an existing directory.', $process->getErrorOutput());
            self::assertFileDoesNotExist($project . '/scan-count.txt');
        } finally {
            unlink($binary);
        }
    }

    /**
     * Verify full scans are cached until source fingerprints change.
     *
     * @return void - Asserts cache reuse before a source edit, a new scan afterward, and a metadata marker in the first result.
     */
    public function testFullScanUsesCacheUntilSourceFingerprintChanges(): void
    {
        $project = $this->projectDir();
        $runner  = $this->runner($this->fakeGruffBinary('counter'));
        $context = $this->context($project);
        self::assertTrue(mkdir($project . '/src/generated'));
        $source = $project . '/src/generated/Generated.php';
        file_put_contents($source, "<?php\nfinal class Generated {}\n");

        $first  = $runner->scanHtml($context, ['paths' => 'src']);
        $second = $runner->scanHtml($context, ['paths' => 'src']);
        file_put_contents($source, "<?php\nfinal class GeneratedChanged {}\n");
        $third = $runner->scanHtml($context, ['paths' => 'src']);

        self::assertStringContainsString('scan 1', $first);
        self::assertStringContainsString('scan 1', $second);
        self::assertStringContainsString('scan 2', $third);
        self::assertSame('2', trim((string)file_get_contents($project . '/scan-count.txt')));
        self::assertStringContainsString('gruff-dashboard-meta', $first);
    }

    /**
     * A new link that leaves the project adds a note to the report, so the dashboard must scan again.
     *
     * @return void - Asserts cache reuse before the link exists and a new scan afterward.
     */
    public function testNewLinkOutsideTheProjectInvalidatesFullScanCache(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('The fixture uses POSIX file links.');
        }
        $project = $this->projectDir();
        $runner  = $this->runner($this->fakeGruffBinary('counter'));
        $context = $this->context($project);

        $runner->scanHtml($context, ['paths' => 'src']);
        $runner->scanHtml($context, ['paths' => 'src']);
        self::assertSame('1', trim((string)file_get_contents($project . '/scan-count.txt')));

        self::assertTrue(symlink(__FILE__, $project . '/src/Outside.php'));
        $runner->scanHtml($context, ['paths' => 'src']);
        self::assertSame('2', trim((string)file_get_contents($project . '/scan-count.txt')));
    }

    /**
     * The scan can belong to another project than the selected folder. That project's files, config and baseline decide the report.
     *
     * @param string $target - How the request reaches the scanned project: an outside path, a link to an outside file, or a subfolder.
     *
     * @return void - Asserts one new scan after each edit in the scanned project and cache reuse while nothing changes.
     */
    #[TestWith(['outside path'])]
    #[TestWith(['outside link'])]
    #[TestWith(['subfolder'])]
    public function testFullScanCacheFollowsTheProjectBeingScanned(string $target): void
    {
        if ($target === 'outside link' && DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('The fixture uses POSIX file links.');
        }
        $scanned = $this->projectDir();
        file_put_contents($scanned . '/composer.json', "{}\n");
        $selected = $target === 'subfolder' ? $scanned . '/src' : $this->projectDir();
        if ($target === 'outside link') {
            self::assertTrue(symlink($scanned . '/src/Example.php', $selected . '/src/Link.php'));
        }
        $query   = ['paths' => ['outside path' => $scanned . '/src', 'outside link' => 'src/Link.php', 'subfolder' => '.'][$target]];
        $runner  = $this->runner($this->fakeGruffBinary('counter'));
        $context = $this->context($selected);
        $changes = [
            'src/Example.php' => "<?php\nfinal class Renamed {}\n",
            '.gruff-php.yaml' => "schemaVersion: gruff-php.config.v0.1\nrules: {}\n",
            'gruff-baseline.json' => "{\"schemaVersion\":\"gruff.baseline.v2\",\"groups\":[]}\n",
        ];

        $runner->scanHtml($context, $query);
        $scans = 1;
        foreach ($changes as $file => $contents) {
            self::assertStringContainsString('scan ' . $scans, $runner->scanHtml($context, $query), 'Unchanged before editing ' . $file);
            file_put_contents($scanned . '/' . $file, $contents);
            $scans++;
            self::assertStringContainsString('scan ' . $scans, $runner->scanHtml($context, $query), 'Edited ' . $file);
        }
    }

    /**
     * Config and baseline paths typed in the form start at the selected subfolder, although the scan uses the project above it.
     *
     * @return void - Asserts a new scan after each typed file changes and after the subfolder becomes a project of its own.
     */
    public function testSubfolderScanFollowsTypedFilesAndItsOwnProjectMarker(): void
    {
        $project = $this->projectDir();
        file_put_contents($project . '/composer.json', "{}\n");
        file_put_contents($project . '/src/custom.yaml', "schemaVersion: gruff-php.config.v0.1\n");
        $query   = ['paths' => 'Example.php', 'config' => 'custom.yaml', 'baseline' => 'accepted.json'];
        $runner  = $this->runner($this->fakeGruffBinary('counter'));
        $context = $this->context($project . '/src');
        $changes = [
            'custom.yaml' => "schemaVersion: gruff-php.config.v0.1\nrules: {}\n",
            'accepted.json' => "{\"schemaVersion\":\"gruff.baseline.v2\",\"groups\":[]}\n",
            'composer.json' => "{}\n",
        ];

        $runner->scanHtml($context, $query);
        $scans = 1;
        foreach ($changes as $file => $contents) {
            file_put_contents($project . '/src/' . $file, $contents);
            $scans++;
            self::assertStringContainsString('scan ' . $scans, $runner->scanHtml($context, $query), 'Edited ' . $file);
        }
    }

    /**
     * An excluded file with an unusable name hides the other files from the cache check, so the dashboard must scan every time.
     *
     * @return void - Asserts that an edit to another file starts a new scan.
     */
    public function testExcludedNonportableNameDoesNotKeepAnOldReport(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('The fixture uses a literal POSIX backslash.');
        }
        $project = $this->projectDir();
        $runner  = $this->runner($this->fakeGruffBinary('counter'));
        $context = $this->context($project);
        file_put_contents($project . '/.gruff-php.yaml', "schemaVersion: gruff-php.config.v0.1\npaths:\n  ignore:\n    - src/odd/**\n");
        self::assertTrue(mkdir($project . '/src/odd'));
        file_put_contents($project . '/src/odd/a\\b.php', "<?php\n");

        $runner->scanHtml($context, ['paths' => 'src']);
        file_put_contents($project . '/src/Example.php', "<?php\nfinal class Renamed {}\n");

        self::assertStringContainsString('scan 2', $runner->scanHtml($context, ['paths' => 'src']));
    }

    /**
     * Verify diff and include-ignored scans bypass the dashboard cache.
     *
     * @return void - Asserts that the two diff requests and two include-ignored requests invoke the stub four times.
     */
    public function testDiffAndIncludeIgnoredScansBypassCache(): void
    {
        $project = $this->projectDir();
        $runner  = $this->runner($this->fakeGruffBinary('counter'));
        $context = $this->context($project);

        $runner->scanHtml($context, ['paths' => 'src', 'scanScope' => 'diff']);
        $runner->scanHtml($context, ['paths' => 'src', 'scanScope' => 'diff']);
        $runner->scanHtml($context, ['paths' => 'src', 'includeIgnored' => '1']);
        $runner->scanHtml($context, ['paths' => 'src', 'includeIgnored' => '1']);

        self::assertSame('4', trim((string)file_get_contents($project . '/scan-count.txt')));
    }

    /**
     * Verify config and baseline file changes invalidate cached full scans.
     *
     * @return void - Asserts cache reuse before a config edit and new scans after that edit and baseline creation.
     */
    public function testConfigAndBaselineChangesInvalidateFullScanCache(): void
    {
        $project = $this->projectDir();
        $runner  = $this->runner($this->fakeGruffBinary('counter'));
        $context = $this->context($project);

        file_put_contents($project . '/.gruff-php.yaml', "schemaVersion: gruff-php.config.v0.1\nrules: {}\n");

        $first  = $runner->scanHtml($context, ['paths' => 'src']);
        $second = $runner->scanHtml($context, ['paths' => 'src']);
        file_put_contents($project . '/.gruff-php.yaml', "schemaVersion: gruff-php.config.v0.1\nrules:\n  size.file-length:\n    enabled: false\n");
        $third = $runner->scanHtml($context, ['paths' => 'src']);
        file_put_contents($project . '/gruff-baseline.json', "{\"schemaVersion\":\"gruff.baseline.v2\",\"groups\":[]}\n");
        $fourth = $runner->scanHtml($context, ['paths' => 'src']);

        self::assertStringContainsString('scan 1', $first);
        self::assertStringContainsString('scan 1', $second);
        self::assertStringContainsString('scan 2', $third);
        self::assertStringContainsString('scan 3', $fourth);
        self::assertSame('3', trim((string)file_get_contents($project . '/scan-count.txt')));
    }

    /**
     * Verify a source rewrite produces a new full-scan result.
     *
     * @return void - Asserts that the result and invocation count advance after the source rewrite.
     */
    public function testContentHashInvalidatesSameSizeSameMtimeChanges(): void
    {
        $project = $this->projectDir();
        $runner  = $this->runner($this->fakeGruffBinary('counter'));
        $context = $this->context($project);
        $file    = $project . '/src/Example.php';
        $mtime   = filemtime($file);
        self::assertIsInt($mtime);

        $first = $runner->scanHtml($context, ['paths' => 'src']);
        file_put_contents($file, "<?php\nfinal class Samplex {}\n");
        touch($file, $mtime);
        $second = $runner->scanHtml($context, ['paths' => 'src']);

        self::assertStringContainsString('scan 1', $first);
        self::assertStringContainsString('scan 2', $second);
        self::assertSame('2', trim((string)file_get_contents($project . '/scan-count.txt')));
    }

    /**
     * Verify config and baseline creation preserves a cached src scan when both are disabled.
     *
     * @return void - Asserts reuse after config and baseline files are created with both exclusions enabled.
     */
    public function testNoConfigAndNoBaselineIgnoreConfigFileChangesForCache(): void
    {
        $project = $this->projectDir();
        $runner  = $this->runner($this->fakeGruffBinary('counter'));
        $context = $this->context($project);
        $query   = ['paths' => 'src', 'noConfig' => '1', 'noBaseline' => '1'];

        $first = $runner->scanHtml($context, $query);
        file_put_contents($project . '/.gruff-php.yaml', "schemaVersion: gruff-php.config.v0.1\nrules: {}\n");
        file_put_contents($project . '/gruff-baseline.json', "{\"schemaVersion\":\"gruff.baseline.v2\",\"groups\":[]}\n");
        $second = $runner->scanHtml($context, $query);

        self::assertStringContainsString('scan 1', $first);
        self::assertStringContainsString('scan 1', $second);
        self::assertSame('1', trim((string)file_get_contents($project . '/scan-count.txt')));
    }

    /**
     * Verify projects using auto-discovered legacy .gruff.yaml invalidate the dashboard cache when that file changes.
     *
     * @return void - Asserts modifying .gruff.yaml triggers a second scan rather than reusing stale cached HTML.
     */
    public function testDefaultConfigAutoDiscoveryInvalidatesCacheForLegacyConfig(): void
    {
        $project = $this->projectDir();
        file_put_contents($project . '/.gruff.yaml', "schemaVersion: gruff-php.config.v0.1\nrules: {}\n");
        $runner  = $this->runner($this->fakeGruffBinary('counter'));
        $context = $this->context($project);
        $query   = ['paths' => 'src'];

        $first = $runner->scanHtml($context, $query);
        file_put_contents($project . '/.gruff.yaml', "schemaVersion: gruff-php.config.v0.1\nrules:\n    size.file-length:\n        threshold: 500\n");
        $second = $runner->scanHtml($context, $query);

        self::assertStringContainsString('scan 1', $first);
        self::assertStringContainsString('scan 2', $second);
        self::assertSame('2', trim((string)file_get_contents($project . '/scan-count.txt')));
    }

    /**
     * Verify invalid project roots render a dashboard error.
     *
     * @return void - Asserts that the returned HTML contains the invalid-directory message and exit code 2.
     */
    public function testInvalidProjectRootRendersError(): void
    {
        $project = $this->projectDir();
        $runner  = $this->runner($this->fakeGruffBinary('counter'));
        $html    = $runner->scanHtml($this->context($project), ['project' => $project . '/missing']);

        self::assertStringContainsString('Project root is not an existing directory.', $html);
        self::assertStringContainsString('Exit code: 2', $html);
    }

    /**
     * Verify empty scan output renders stderr detail.
     *
     * @return void - Asserts that the returned HTML contains the missing-output message and the stub's stderr detail.
     */
    public function testEmptyScanOutputRendersErrorDetail(): void
    {
        $project = $this->projectDir();
        $runner  = $this->runner($this->fakeGruffBinary('empty'));
        $html    = $runner->scanHtml($this->context($project), ['paths' => 'src']);

        self::assertStringContainsString('The scan did not produce HTML output.', $html);
        self::assertStringContainsString('empty-output', $html);
    }

    /**
     * Verify timed out scan processes render a dashboard error.
     *
     * @return void - Asserts that the returned HTML contains the missing-output message and timeout detail.
     */
    public function testTimedOutScanRendersErrorDetail(): void
    {
        $project                 = $this->projectDir();
        $runner                  = $this->runner($this->fakeGruffBinary('slow'));
        $dashboardRequestContext = new DashboardRequestContext($this->input(), $project, $project, 0.01, '127.0.0.1', 8765);
        $html                    = $runner->scanHtml($dashboardRequestContext, ['paths' => 'src']);

        self::assertStringContainsString('The scan did not produce HTML output.', $html);
        self::assertStringContainsString('exceeded the timeout', $html);
    }

    /**
     * Build a runner fixture.
     *
     * @param string $binary - Stub script path supplied to the runner for scan requests.
     *
     * @return DashboardScanRunner - Runner that uses the supplied binary path for scan subprocesses.
     */
    private function runner(string $binary): DashboardScanRunner
    {
        return new DashboardScanRunner($binary, new DashboardStateFactory(), new DashboardPageRenderer());
    }

    /**
     * Build a request context for a project.
     *
     * @param string $project - Project directory used as both the scan root and launch root.
     *
     * @return DashboardRequestContext - loopback request context rooted at the project with a short scan timeout
     */
    private function context(string $project): DashboardRequestContext
    {
        return new DashboardRequestContext($this->input(), $project, $project, 5.0, '127.0.0.1', 8765);
    }

    /**
     * Build dashboard console input defaults.
     *
     * @return ArrayInput - Input with a paths argument and dashboard options; no values are explicitly supplied.
     */
    private function input(): ArrayInput
    {
        return new ArrayInput([], new InputDefinition([
                                                          new InputArgument('paths', InputArgument::IS_ARRAY | InputArgument::OPTIONAL),
                                                          new InputOption('fail-on', null, InputOption::VALUE_REQUIRED, '', 'none'),
                                                          new InputOption('config', null, InputOption::VALUE_REQUIRED),
                                                          new InputOption('baseline', null, InputOption::VALUE_OPTIONAL),
                                                          new InputOption('no-baseline', null, InputOption::VALUE_NONE),
                                                          new InputOption('no-config', null, InputOption::VALUE_NONE),
                                                          new InputOption('diff', null, InputOption::VALUE_NONE),
                                                          new InputOption('include-ignored', null, InputOption::VALUE_NONE),
                                                      ]));
    }

    /**
     * Create a temporary dashboard project.
     *
     * @return string - absolute path to a freshly seeded temp project (src/Example.php), tracked for teardown removal
     */
    private function projectDir(): string
    {
        $project = sys_get_temp_dir() . '/gruff-dashboard-scan-' . bin2hex(random_bytes(6));
        mkdir($project . '/src', 0777, true);
        file_put_contents($project . '/src/Example.php', "<?php\nfinal class Example {}\n");
        $this->tempDirs[] = $project;

        return $project;
    }

    /**
     * Create a fake gruff-php executable.
     *
     * @param string $mode - 'empty' writes stderr, 'slow' delays, and every other value emits counted HTML.
     *
     * @return string - Filesystem path to the executable stub generated for the requested mode.
     */
    private function fakeGruffBinary(string $mode): string
    {
        $binary = sys_get_temp_dir() . '/gruff-dashboard-scan-bin-' . bin2hex(random_bytes(6)) . '.php';
        $script = match ($mode) {
            'empty' => "<?php fwrite(STDERR, 'empty-output');\n",
            'slow' => "<?php usleep(200000);\n",
            default => <<<'PHP'
<?php
$counter = getcwd() . '/scan-count.txt';
$count = is_file($counter) ? (int) file_get_contents($counter) : 0;
$count++;
file_put_contents($counter, (string) $count);
echo '<!doctype html><html><body>scan ' . $count . '</body></html>';
PHP,
        };

        file_put_contents($binary, $script);
        chmod($binary, 0755);

        return $binary;
    }

    /**
     * Recursively remove a temporary directory.
     *
     * @param string $directory - Directory tree to delete; paths that are not directories are left alone.
     *
     * @return void - Deletes directory contents and the directory itself, or does nothing for a non-directory.
     */
    private function removeDir(string $directory): void
    {
        // A missing fixture needs no cleanup when the test stopped before creating it.
        if (!is_dir($directory)) {
            return;
        }

        $items = array_diff(scandir($directory) ?: [], ['.', '..']);

        // Clean up each discovered fixture entry inside the test's temporary project.
        foreach ($items as $item) {
            $path = $directory . '/' . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }

        rmdir($directory);
    }
}

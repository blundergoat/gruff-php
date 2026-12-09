<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Console;

use Symfony\Component\Process\Process;

/**
 * Checks the security rules 0.7.0 turns on, and the three it adds, behave like any default-on rule from the command line.
 * Default scans and the hook report them; baselines, the built-in test-path skip and rule exclusion remove them; no output
 * repeats the password written in a URL. Two older default-on rules that no measurement backs yet keep a firing and a quiet control.
 */
final class DefaultSecurityRulesCliTest extends CliTestCase
{
    /**
     * Password written into a plaintext URL; no report or baseline may repeat it.
     */
    private const URL_PASSWORD = 'sentinel-billing-password';

    /**
     * Rule ids this test expects a default scan to report.
     *
     * @var list<string> - The three rules turned on and the three added in 0.7.0.
     */
    private const NEW_DEFAULT_RULES = [
        'security.debug-mode-enabled',
        'security.disabled-ssl-verification',
        'security.header-injection',
        'security.jwt-verify-bypass',
        'security.plaintext-transport-literal',
        'security.timing-safe-comparison',
    ];

    /**
     * Checks a default scan and the hook report the three turned-on rules once each, and leave each documented safe shape quiet.
     *
     * @return void - Asserts the reported line and rule pairs, the hook contract and its exit codes.
     */
    public function testTurnedOnRulesReportByDefaultInScanAndHook(): void
    {
        $project = $this->writeProject([
            'src/Debug.php'  => "<?php\nini_set('display_errors', '1');\nini_set('display_errors', '0');\nif (WP_DEBUG_DISPLAY) {\n    ini_set('display_errors', '1');\n}\n",
            'src/Tls.php'    => "<?php\nfunction fetch(string \$url): void\n{\n    \$handle = curl_init(\$url);\n"
                                . "    curl_setopt(\$handle, CURLOPT_SSL_VERIFYPEER, false);\n    curl_setopt(\$handle, CURLOPT_SSL_VERIFYPEER, true);\n"
                                . "    curl_setopt(\$handle, CURLOPT_SSL_VERIFYHOST, 2);\n}\n",
            'src/Header.php' => "<?php\nheader('Location: ' . \$_GET['next']);\nheader(\$_SERVER['SERVER_PROTOCOL'] . ' 404 Not Found');\n"
                                . "header('X-Page: ' . (int) \$_GET['page']);\n",
        ]);

        try {
            $report = $this->decodeJsonOutput($this->gruff($project, ['analyse', '--format', 'json']));
            self::assertSame([
                'src/Debug.php:2 security.debug-mode-enabled',
                'src/Header.php:2 security.header-injection',
                'src/Tls.php:5 security.disabled-ssl-verification',
            ], $this->securityRows($report, self::NEW_DEFAULT_RULES));

            $hookArgs = ['hook', '--format', 'json', 'src/Debug.php', 'src/Tls.php', 'src/Header.php'];
            $hook     = $this->gruff($project, $hookArgs, 0);
            $payload  = $this->decodeJsonOutput($hook);
            self::assertSame('gruff.hook.v2', $payload['contractVersion'] ?? null);
            self::assertSame(3, count($this->securityRows($payload, self::NEW_DEFAULT_RULES)));
            $this->gruff($project, [...$hookArgs, '--fail-on', 'warning'], 1);
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Pins process-command-construction and reflected-xss as default-on, with one firing and one quiet control each.
     * docs/rules.md lists both as insufficiently measured, so this keeps any change to their defaults or detection visible.
     *
     * @return void - Asserts each rule reports its unescaped line and not its escaped one.
     */
    public function testTwoInsufficientDefaultOnRulesKeepTheirBehaviour(): void
    {
        $project = $this->writeProject([
            'src/Shell.php' => "<?php\nfunction run(string \$dir): void\n{\n    shell_exec('ls ' . \$dir);\n    shell_exec('ls ' . escapeshellarg(\$dir));\n}\n",
            'src/View.php'  => "<?php\necho \$_GET['q'];\necho htmlspecialchars(\$_GET['q']);\n",
        ]);

        try {
            $report = $this->decodeJsonOutput($this->gruff($project, ['analyse', '--format', 'json']));
            self::assertSame(
                ['src/Shell.php:4 security.process-command-construction', 'src/View.php:2 security.reflected-xss'],
                $this->securityRows($report, ['security.process-command-construction', 'security.reflected-xss']),
            );
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Checks the six rules follow the built-in test-path skip, rule exclusion, baselines and redaction like any default-on rule.
     *
     * @return void - Asserts one finding per rule, the skip rows, an excluded run, secret-free JSON, text and baseline, and an empty baselined run.
     */
    public function testDefaultSecurityRulesFollowBaselineSkipAndRedaction(): void
    {
        $files   = $this->findingFiles();
        $project = $this->writeProject([...$files, ...$this->exampleCopies($files)]);

        try {
            $json   = $this->gruff($project, ['analyse', '--format', 'json']);
            $report = $this->decodeJsonOutput($json);
            self::assertSame(count(self::NEW_DEFAULT_RULES), count($this->securityRows($report, self::NEW_DEFAULT_RULES)));
            self::assertSame(self::NEW_DEFAULT_RULES, $this->auditRules($report, 'built-in'));
            $excluded = $this->gruff($project, ['analyse', '--format', 'json', '--exclude-rule', implode(',', self::NEW_DEFAULT_RULES)]);
            self::assertSame([], $this->securityRows($this->decodeJsonOutput($excluded), self::NEW_DEFAULT_RULES));

            $text = $this->gruff($project, ['analyse', '--format', 'text']);
            self::assertStringNotContainsString(self::URL_PASSWORD, $json->getOutput() . $text->getOutput());

            $this->gruff($project, ['analyse', '--format', 'json', '--generate-baseline', 'baseline.json'], 0);
            $baseline = (string) file_get_contents($project . '/baseline.json');
            self::assertStringNotContainsString(self::URL_PASSWORD, $baseline);
            foreach (self::NEW_DEFAULT_RULES as $ruleId) {
                self::assertStringContainsString($ruleId, $baseline);
            }

            $baselined = $this->gruff($project, ['analyse', '--format', 'json', '--baseline', 'baseline.json', '--fail-on', 'warning'], 0);
            self::assertSame([], $this->securityRows($this->decodeJsonOutput($baselined), self::NEW_DEFAULT_RULES));
        } finally {
            $this->removeDir($project);
        }
    }

    /**
     * Returns one production file per rule, each holding one finding.
     *
     * @return array<string, string> - PHP source keyed by project-relative path.
     */
    private function findingFiles(): array
    {
        return [
            'src/Debug.php'   => "<?php\nini_set('display_errors', '1');\n",
            'src/Tls.php'     => "<?php\nfunction fetch(\$handle): void { curl_setopt(\$handle, CURLOPT_SSL_VERIFYPEER, false); }\n",
            'src/Header.php'  => "<?php\nheader('Location: ' . \$_GET['next']);\n",
            'src/Token.php'   => "<?php\n\$claims = JWT::decode(\$_SERVER['HTTP_AUTHTOKEN'], 'k', false);\n",
            'src/Billing.php' => "<?php\nfopen('http://svc:" . self::URL_PASSWORD . "@billing.example.net:8443/charge', 'r');\n",
            'src/Webhook.php' => "<?php\nfunction ok(string \$b, string \$g, string \$k): bool { return hash_hmac('sha256', \$b, \$k) === \$g; }\n",
        ];
    }

    /**
     * Copies each production file under examples/, where the built-in test-path skip hides security findings.
     *
     * @param array<string, string> $files - PHP source keyed by src/ path.
     *
     * @return array<string, string> - The same sources keyed by examples/ path.
     */
    private function exampleCopies(array $files): array
    {
        $copies = [];
        foreach ($files as $path => $source) {
            $copies['examples/' . basename($path)] = $source;
        }

        return $copies;
    }

    /**
     * Writes a temporary project holding the given files.
     *
     * @param array<string, string> $contentsByPath - File contents keyed by project-relative path.
     *
     * @return string - Project root; the caller removes it.
     */
    private function writeProject(array $contentsByPath): string
    {
        $project = $this->tempDir();
        foreach ($contentsByPath as $relativePath => $contents) {
            $directory = dirname($project . '/' . $relativePath);
            if (!is_dir($directory)) {
                self::assertTrue(mkdir($directory, 0777, true), $directory);
            }

            self::assertNotFalse(file_put_contents($project . '/' . $relativePath, $contents), $relativePath);
        }

        return $project;
    }

    /**
     * Runs gruff-php in the project with the default rules and no config file, and checks its exit code.
     *
     * Analyse runs also skip the cache and read ignored paths, and get --fail-on none and --no-baseline unless they set their own.
     *
     * @param string       $project - Project root, used as the working directory.
     * @param list<string> $args - Command and options, starting with analyse or hook.
     * @param int          $expectedExit - Exit code the run must return.
     *
     * @return Process - The finished process.
     */
    private function gruff(string $project, array $args, int $expectedExit = 0): Process
    {
        $defaults = $args[0] === 'analyse' ? ['--no-config', '--no-cache', '--include-ignored'] : ['--no-config'];
        $failOn   = $args[0] === 'analyse' && !in_array('--fail-on', $args, true) ? ['--fail-on', 'none'] : [];
        $baseline = $args[0] === 'analyse' && !in_array('--baseline', $args, true) && !in_array('--generate-baseline', $args, true) ? ['--no-baseline'] : [];
        $process  = new Process([PHP_BINARY, self::PROJECT_ROOT . '/bin/gruff-php', ...$args, ...$defaults, ...$failOn, ...$baseline], $project);
        $process->run();
        self::assertSame($expectedExit, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        return $process;
    }

    /**
     * Lists a report's findings for the given rules as "file:line rule", sorted.
     *
     * @param array<string, mixed> $report - Decoded analyse or hook report.
     * @param list<string>         $ruleIds - Rules to keep.
     *
     * @return list<string> - One entry per finding.
     */
    private function securityRows(array $report, array $ruleIds): array
    {
        $rows = [];
        foreach (is_array($report['findings'] ?? null) ? $report['findings'] : [] as $finding) {
            $finding = $this->decodedJsonObject($finding);
            $ruleId = $finding['ruleId'] ?? null;
            if (is_string($ruleId) && in_array($ruleId, $ruleIds, true)) {
                $file   = is_string($finding['file'] ?? null) ? $finding['file'] : '';
                $rows[] = sprintf('%s:%d %s', $file, is_int($finding['line'] ?? null) ? $finding['line'] : 0, $ruleId);
            }
        }

        sort($rows);

        return $rows;
    }

    /**
     * Lists the sorted, distinct security rules a report's suppression rows of one source name.
     *
     * @param array<string, mixed> $report - Decoded analyse report.
     * @param string               $source - Suppression source, such as built-in.
     *
     * @return list<string> - Rule ids.
     */
    private function auditRules(array $report, string $source): array
    {
        $rules = [];
        foreach (is_array($report['suppressions'] ?? null) ? $report['suppressions'] : [] as $row) {
            $row = $this->decodedJsonObject($row);
            if (($row['source'] ?? null) === $source && is_string($row['rule'] ?? null) && str_starts_with($row['rule'], 'security.')) {
                $rules[] = $row['rule'];
            }
        }

        $rules = array_values(array_unique($rules));
        sort($rules);

        return $rules;
    }
}

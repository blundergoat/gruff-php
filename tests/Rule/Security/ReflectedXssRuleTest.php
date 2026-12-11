<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Rule\Security;

use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Rules\Security\ReflectedXssRule;
use GruffPhp\Engine\Source\SourceFile;
use PHPUnit\Framework\TestCase;

/**
 * Covers the reflected-XSS rule: request data reaching output sinks, with
 * escaping/casting recognised as safe and local aliases followed in-scope.
 * Inline cases also check JSON response headers and top-level CLI guards.
 */
final class ReflectedXssRuleTest extends TestCase
{
    /**
     * Check nested writes and reads in output expressions against their evaluation order.
     * @return void - Asserts the two raw outputs and the quiet scalar result.
     */
    public function testAssignmentsAreVisibleAfterTheirValuesAreEvaluated(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
$raw = $_GET['q'];
$raw = strlen($copy = $raw);
echo $copy;
echo (($value = $_GET['x']) === '') ? 'empty' : $value;
echo strlen($quiet = $_GET['length']);
PHP);
        self::assertSame([4, 5], array_column($findings, 'line'));
    }

    /**
     * Distinguishes read-only server identification from request fields and an unknown key.
     * @return void - Asserts only the sources that may come from the HTTP request.
     */
    public function testServerSoftwareIsMetadataInReadOnlyFiles(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
echo $_SERVER['SERVER_SOFTWARE'];
$software = $_SERVER['SERVER_SOFTWARE'] ?? 'unknown';
echo $software;
printf('%s', $_SERVER['SERVER_SOFTWARE']);
echo $_SERVER['HTTP_HOST'];
echo $_SERVER[$field];
echo $_SERVER['SERVER_SOFTWARE'], $_GET['theme'];
PHP);

        self::assertEqualsCanonicalizing([6, 7, 8], array_column($findings, 'line'));
    }

    /**
     * Keeps the warning when local code can replace the server identification value.
     * @return void - Asserts the reflected value for writes, aliases and includes.
     */
    public function testServerSoftwareKeepsWarningAfterPossibleOverwrite(): void
    {
        $beforeOutput = [
            "\$_SERVER['SERVER_SOFTWARE'] = \$_GET['name'];",
            "\$_SERVER = \$_GET['server'];",
            "\$field = &\$_SERVER['SERVER_SOFTWARE'];",
            "mutate(\$_SERVER['SERVER_SOFTWARE']);",
            "\$GLOBALS['_SERVER'] = \$_GET['server'];",
            "include __DIR__ . '/bootstrap.php';",
            'extract($_GET);',
        ];

        foreach ($beforeOutput as $setup) {
            $source = "<?php\n" . $setup . "\necho \$_SERVER['SERVER_SOFTWARE'];\n";
            self::assertSame([3], array_column($this->findingsForSource($source), 'line'), $setup);
        }
    }

    /** Project root used to resolve fixtures. */
    private const PROJECT_ROOT = __DIR__ . '/../../..';

    /** Fixture exercising unsafe and safe output sinks. */
    private const FIXTURE = 'tests/Fixtures/Security/reflected-xss.php';

    /**
     * Verify only unescaped request-derived output is flagged.
     *
     * @return void - Asserts the fixture's six unsafe sink locations after sorting.
     */
    public function testUnescapedRequestOutputDetected(): void
    {
        $findings = $this->findings(self::FIXTURE);

        $lines = array_map(static fn(Finding $finding): ?int => $finding->line, $findings);
        sort($lines);

        // The expected lines cover direct echo, concatenated echo, print, printf, aliased echo, and server echo sinks in fixture order.
        self::assertSame([19, 29, 39, 49, 60, 70], $lines);
    }

    /**
     * Verifies that echoing a comparison, literal choice or length of request data is quiet.
     * Raw values that reach echo through a ternary, ?: or a conditional overwrite still report.
     *
     * @return void - Asserts findings on lines 8, 9 and 13, and on line 7 of the aliased-length case.
     */
    public function testScalarResultsPreserveRawValueFindings(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
namespace Fixture;
$raw = $_GET['value'];
$comparison = $raw === '';
$literalChoice = $raw === '' ? 'empty' : 'present';
$length = \strlen($raw);
echo $comparison, $literalChoice, $length, \count($_GET);
echo $comparison ? $raw : 'fixed';
echo $raw ?: 'fixed';
if ($enabled) {
    $raw = \strlen($raw);
}
echo $raw;
PHP);

        $lines = array_column($findings, 'line');
        sort($lines);
        self::assertSame([8, 9, 13], $lines);

        $aliased = $this->findingsForSource(<<<'PHP'
<?php
$raw = $_GET['value'];
$length = strlen($raw);
if ($enabled) {
    $raw = $length;
}
echo $raw;
PHP);

        self::assertSame([7], array_column($aliased, 'line'));
    }

    /**
     * Keeps both raw values from the submitted branch visible after the alternate branch assigns defaults.
     *
     * @return void - Checks both direct outputs and keeps the later, guaranteed overwrites quiet.
     */
    public function testAlternateDefaultsPreserveRawRequestValues(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
if (isset($_POST['submitted'])) {
    if ($encode) {
        $color = $text = htmlspecialchars($_POST['color']);
    } else {
        $color = $text = $_REQUEST['color'];
    }
} else {
    $color = $text = 'eecccc';
}
echo $text;
echo '<div style="background-color:#' . $color . '">';
$copy = $text;
echo $copy;
$text = htmlspecialchars($text);
echo $text;
if ($restoreDefault) {
    $color = 'eecccc';
    echo $color;
}
PHP);

        self::assertSame([11, 12, 14], array_column($findings, 'line'));
    }

    /**
     * Keeps a raw write on a returning branch from reaching an output after that branch.
     * @return void - Asserts the output with a safe, reachable default stays quiet.
     */
    public function testReturningBranchDoesNotReachOutput(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
function title(bool $preview): void {
    if ($preview) {
        $label = $_GET['title'];
        return;
    } else {
        $label = 'Untitled';
    }
    echo $label;
}
PHP);

        self::assertSame([], $findings);
    }

    /**
     * Verifies that request data echoed through a userland strlen() or an import aliased as count() still reports.
     * Calls that resolve to the global strlen(), by leading backslash or use-function alias, stay quiet.
     *
     * @return void - Asserts findings only on lines 6 and 7.
     */
    public function testUserlandLengthFunctionsStillCarryRequestData(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
namespace Fixture;
use function Other\identity as count;
use function strlen as globalLength;
function strlen(string $value): string { return $value; }
echo strlen($_GET['value']);
echo count($_GET['value']);
echo \strlen($_GET['value']);
echo globalLength($_GET['value']);
PHP);

        self::assertSame([6, 7], array_column($findings, 'line'));
    }

    /**
     * Verifies that an unqualified strlen() call inside a namespace still reports request data.
     * PHP may resolve it to a namespaced function declared in another file.
     *
     * @return void - Asserts one finding on line 3.
     */
    public function testUnqualifiedNamespacedLengthCallRetainsFinding(): void
    {
        $findings = $this->findingsForSource("<?php\nnamespace Fixture;\necho strlen(\$_GET['value']);\n");

        self::assertSame([3], array_column($findings, 'line'));
    }

    /**
     * Verifies that a goto skipping a later strlen() overwrite still reports the raw request value it echoes.
     *
     * @return void - Asserts one finding on line 6.
     */
    public function testJumpPreservesTheEarlierRawValue(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
$value = $_GET['value'];
if ($enabled) { goto print_value; }
$value = strlen($value);
print_value:
echo $value;
PHP);

        self::assertSame([6], array_column($findings, 'line'));
    }

    /**
     * Verify finding classifications and recognised sink names in the reflected-XSS fixture.
     *
     * @return void - Asserts six warnings with security pillar, medium confidence and allowed sink labels.
     */
    public function testFindingsCarryStableMetadataAndNoRawValues(): void
    {
        $findings = $this->findings(self::FIXTURE);

        self::assertCount(6, $findings);
        self::assertSame(array_fill(0, 6, Severity::Warning), array_map(static fn(Finding $finding): Severity => $finding->severity, $findings));
        self::assertSame(array_fill(0, 6, Pillar::Security), array_map(static fn(Finding $finding): Pillar => $finding->pillar, $findings));
        self::assertSame(array_fill(0, 6, Confidence::Medium), array_map(static fn(Finding $finding): Confidence => $finding->confidence, $findings));

        $sinks        = array_map(static fn(Finding $finding): mixed => $finding->metadata['sink'] ?? null, $findings);
        $allowedSinks = ['echo', 'print', 'printf', 'vprintf'];
        $unknownSinks = array_values(array_filter(
                                         $sinks,
                                         static fn(mixed $sink): bool => !is_string($sink) || !in_array($sink, $allowedSinks, true),
                                     ));
        self::assertSame([], $unknownSinks);
        self::assertContains('echo', $sinks);
        self::assertContains('print', $sinks);
        self::assertContains('printf', $sinks);
    }

    /**
     * Verify escaped, cast, literal and untainted output is not flagged in the fixture.
     *
     * @return void - Asserts reported lines are non-null and stay within the fixture's unsafe section.
     */
    public function testEscapedAndSafeOutputIgnored(): void
    {
        $findings = $this->findings(self::FIXTURE);

        // Every safe method (escapedEcho, castEcho, escapedAlias, literalEcho,
        // bladeEscapeHelper, safePrintf, nonTaintedLocal) is defined after the
        // last unsafe sink in serverEcho, so later findings would flag safe output.
        foreach ($findings as $finding) {
            self::assertNotNull($finding->line, 'Reflected-XSS findings must remain line-addressable.');
            self::assertLessThanOrEqual(70, $finding->line, 'Safe output below line 70 must not fire.');
        }
    }

    /**
     * Verify JSON encoding does not count as escaping for an HTML output sink.
     *
     * @return void - Asserts one finding on the echoed JSON expression.
     */
    public function testJsonEncodeDoesNotCountAsHtmlEscaping(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
function render(): void
{
    echo json_encode($_GET['name']);
}
PHP);

        self::assertCount(1, $findings);
        self::assertSame(4, $findings[0]->line);
    }

    /**
     * Verify WordPress's HTML escapers count as escaping while esc_url_raw(), which does not encode for HTML, still fires.
     *
     * @return void - Asserts one finding at the esc_url_raw sink.
     */
    public function testWordPressEscapersCountAsHtmlEscaping(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
function renderWordPress(): void
{
    echo esc_html($_GET['name']);
    echo '<a href="' . esc_url($_GET['next']) . '">';
    echo '<input value="' . esc_attr($_GET['page']) . '">';
    echo '<textarea>' . esc_textarea($_GET['body']) . '</textarea>';
    echo esc_url_raw($_GET['next']);
}
PHP);

        self::assertCount(1, $findings);
        self::assertSame(8, $findings[0]->line);
    }

    /**
     * Verify a namespaced function cannot pass as the global WordPress textarea escaper.
     *
     * @return void - Asserts one finding at the call to the local function.
     */
    public function testTextareaEscaperRequiresGlobalFunction(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
namespace App;
function esc_textarea(string $text): string
{
    return $text;
}
echo \esc_textarea($_GET['body']);
echo esc_textarea($_GET['body']);
PHP);

        self::assertCount(1, $findings);
        self::assertSame(8, $findings[0]->line);
    }

    /**
     * Verifies that a textarea row count stays quiet and that a same-named user function still reports.
     *
     * @return void - Asserts one finding for output from the local substr_count() function.
     */
    public function testSubstringCountReturnsAnInteger(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
namespace Fixture;
function substr_count(string $value, string $needle): string { return $value; }
$content = $_GET['content'];
echo '<textarea rows="' . (\substr_count($content, "\n") + 1) . '">';
echo substr_count($content, "\n");
PHP);

        self::assertSame([6], array_column($findings, 'line'));
    }

    /**
     * Checks that a parsed timestamp carries no request text and a shadowed date parser can still carry it.
     * @return void - Asserts the lookalike and the unrelated raw argument still report.
     */
    public function testParsedTimestampDoesNotReflectRequestText(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
namespace Fixture;
function strtotime(string $text): string { return $text; }
$date = $_GET['date'];
printf('%s ago', human_time_diff(\strtotime($date)));
echo strtotime($date);
printf('%s %s', \strtotime($date), $_GET['label']);
PHP);

        self::assertSame([6, 7], array_column($findings, 'line'));
    }

    /**
     * Verify probe results and numeric formatter inputs are unreported in this snippet.
     * Separator arguments and an isset-guarded raw value still produce findings.
     *
     * @return void - Asserts findings only for the two separator inputs and the guarded raw output.
     */
    public function testProbesAndNumberFormattersCarryNoMarkup(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
function numbers(): void
{
    echo absint($_GET['page']);
    echo number_format_i18n($_GET['count']) . '+';
    echo number_format($_GET['n'], 2, '.', $_GET['sep']);
    echo number_format(decimal_separator: $_GET['sep'], num: 5);
    echo isset($_GET['debug']) ? 'on' : 'off';
    echo empty($_GET['q']) ? 'none' : 'some';
    echo isset($_GET['a']) ? $_GET['a'] : '';
    $page = isset($_REQUEST['paged']) ? absint($_REQUEST['paged']) : 1;
    echo $page;
}
PHP);

        self::assertSame([6, 7, 10], array_map(static fn(Finding $finding): ?int => $finding->line, $findings));
    }

    /**
     * Verify plain JSON outputs stay quiet under recognised JSON headers, including aliased output.
     * Overwritten or conditional headers, JSONP and output preceding the header retain findings.
     *
     * @return void - Asserts the exact ordered finding locations for the response-header cases.
     */
    public function testJsonEncodeCountsOnlyInAJsonResponse(): void
    {
        $findings = $this->findingsForSource(<<<'PHP'
<?php
function api(): void
{
    header('Content-Type: application/json');
    echo json_encode($_GET['q']);
}
function apiThenHtml(): void
{
    header('Content-Type: application/json');
    header('Content-Type: text/html');
    echo json_encode($_GET['q']);
}
function apiThenComputed(string $type): void
{
    header('Content-Type: application/json');
    header('Content-Type: ' . $type);
    echo json_encode($_GET['q']);
}
function problemJsonWithCacheHeader(): void
{
    header('Content-Type: application/problem+json');
    header('Cache-Control: no-cache');
    echo json_encode($_GET['q']);
}
function jsonp(): void
{
    header('Content-Type: application/json');
    echo $_GET['callback'] . '(' . json_encode($_GET['q']) . ')';
}
function conditionalJson(bool $ok): void
{
    if ($ok) {
        header('Content-Type: application/json');
    }
    echo json_encode($_GET['q']);
}
function jsonThenConditionalHtml(bool $ok): void
{
    header('Content-Type: application/json');
    if ($ok) {
        header('Content-Type: text/html');
    }
    echo json_encode($_GET['q']);
}
function headerInUncalledClosure(): void
{
    header('Content-Type: application/json');
    $fallback = static function (): void {
        header('Content-Type: text/html');
    };
    echo json_encode($_GET['q']);
}
function headerAfterOutput(): void
{
    echo json_encode($_GET['q']);
    header('Content-Type: application/json');
}
function aliasedJson(): void
{
    $body = '';
    $body .= json_encode($_GET['q']);
    header('Content-Type: application/json');
    echo $body;
}
PHP);

        self::assertSame([11, 17, 28, 35, 43, 55], array_map(static fn(Finding $finding): ?int => $finding->line, $findings));
    }

    /**
     * Verify output after a top-level guard that stops every SAPI but the CLI is quiet, in both operand orders and with
     * throw, exit or return.
     *
     * @return void - Asserts throw and return guards stay quiet, while output before the exit guard is still flagged.
     */
    public function testOutputAfterACliOnlyGuardIsQuiet(): void
    {
        $throwGuard = $this->findingsForSource(<<<'PHP'
<?php
if ('cli' !== \PHP_SAPI) {
    throw new Exception('CLI only');
}
echo $_SERVER['argv'][1];
PHP);
        $exitGuard = $this->findingsForSource(<<<'PHP'
<?php
echo $_GET['early'];
if (php_sapi_name() != 'cli') {
    exit(1);
}
echo $_GET['late'];
PHP);
        $returnGuard = $this->findingsForSource(<<<'PHP'
<?php
if (PHP_SAPI !== 'cli') {
    return;
}
echo $_GET['x'];
PHP);

        self::assertSame([], $throwGuard);
        self::assertSame([2], array_map(static fn(Finding $finding): ?int => $finding->line, $exitGuard));
        self::assertSame([], $returnGuard);
    }

    /**
     * Verify guard shapes outside the recognised top-level CLI pattern leave request output reported.
     *
     * @return void - Asserts one finding for each unsupported guard shape.
     */
    public function testOtherSapiChecksDoNotQuietOutput(): void
    {
        $sources = [
            'guard inside a function' => "<?php\nfunction run(): void\n{\n    if ('cli' !== PHP_SAPI) {\n        return;\n    }\n    echo \$_GET['x'];\n}\n",
            'guard with an else'      => "<?php\nif ('cli' !== PHP_SAPI) {\n    throw new Exception('x');\n} else {\n    echo 'cli';\n}\necho \$_GET['x'];\n",
            'guard that only logs'    => "<?php\nif ('cli' !== PHP_SAPI) {\n    error_log('not cli');\n}\necho \$_GET['x'];\n",
            'positive cli test'       => "<?php\nif ('cli' === PHP_SAPI) {\n    throw new Exception('x');\n}\necho \$_GET['x'];\n",
            'another sapi literal'    => "<?php\nif ('fpm-fcgi' !== PHP_SAPI) {\n    throw new Exception('x');\n}\necho \$_GET['x'];\n",
            'another constant'        => "<?php\nif ('cli' !== PHP_OS) {\n    throw new Exception('x');\n}\necho \$_GET['x'];\n",
        ];

        foreach ($sources as $case => $source) {
            self::assertCount(1, $this->findingsForSource($source), $case);
        }
    }

    /**
     * Verify a JSON header after earlier output and a hoisted function called before a CLI guard remain reported.
     *
     * @return void - Asserts findings for the post-output JSON header and pre-guard function call, while keeping a leading-guard function quiet.
     */
    public function testJsonHeaderAfterOutputAndFunctionCalledBeforeCliGuardRemainReported(): void
    {
        $postOutputJson = $this->findingsForSource(<<<'PHP'
<?php
function mixedResponse(): void
{
    echo '<!doctype html>';
    flush();
    header('Content-Type: application/json');
    echo json_encode($_GET['q']);
}
PHP);
        $calledBeforeGuard = $this->findingsForSource(<<<'PHP'
<?php
render();
if (PHP_SAPI !== 'cli') {
    exit(1);
}
function render(): void
{
    echo $_GET['x'];
}
PHP);
        $declaredAfterLeadingGuard = $this->findingsForSource(<<<'PHP'
<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
function renderCli(): void
{
    echo $_GET['x'];
}
PHP);

        self::assertSame([7], array_map(static fn (Finding $finding): ?int => $finding->line, $postOutputJson));
        self::assertSame([8], array_map(static fn (Finding $finding): ?int => $finding->line, $calledBeforeGuard));
        self::assertSame([], $declaredAfterLeadingGuard);
    }

    /**
     * Analyse a fixture and return only reflected-XSS findings.
     *
     * @param string $displayPath - Root-relative fixture path used for loading and finding display.
     *
     * @return list<Finding> - reflected-XSS findings for the fixture in registry order; empty when the rule fires none
     */
    private function findings(string $displayPath): array
    {
        $unit     = (new PhpFileParser())->parse(new SourceFile(
                                                     self::PROJECT_ROOT . '/' . $displayPath,
                                                     $displayPath,
                                                     SourceFile::TYPE_PHP,
                                                 ));
        $registry = RuleRegistry::defaults();
        $findings = $registry->analyse([$unit], new RuleContext(self::PROJECT_ROOT, AnalysisConfig::fromRegistry($registry)));

        return array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->ruleId === ReflectedXssRule::ID));
    }

    /**
     * Analyse inline PHP source and return reflected-XSS findings.
     *
     * @param string $source - PHP source to parse.
     *
     * @return list<Finding> - reflected-XSS findings for the source
     */
    private function findingsForSource(string $source): array
    {
        $path = tempnam(sys_get_temp_dir(), 'gruff-xss-');
        self::assertIsString($path);
        file_put_contents($path, $source);

        try {
            $unit = (new PhpFileParser())->parse(new SourceFile($path, 'inline.php', SourceFile::TYPE_PHP));
            $registry = RuleRegistry::defaults();
            $findings = $registry->analyse([$unit], new RuleContext(self::PROJECT_ROOT, AnalysisConfig::fromRegistry($registry)));

            return array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->ruleId === ReflectedXssRule::ID));
        } finally {
            unlink($path);
        }
    }
}

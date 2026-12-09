<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Rule\Security;

use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Engine\Source\SourceFile;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Rules\Security\PlaintextTransportLiteralRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers security.plaintext-transport-literal: an http:// URL naming a remote host that reaches cURL, a stream read or a known HTTP client.
 * Each case is a whole file analysed with the default registry; quiet cases cover local hosts, open hosts and non-client receivers.
 */
final class PlaintextTransportLiteralRuleTest extends TestCase
{
    /**
     * Sources and the lines the rule must report in each.
     *
     * @return array<string, array{string, list<int>}> - PHP source and its expected finding lines, keyed by case name.
     */
    public static function sourceCases(): array
    {
        return [
            'stream read of a remote literal reports'                  => ["<?php\nfile_get_contents('http://feeds.example.org/rss');\n", [2]],
            'curl_init, CURLOPT_URL and an option map report'          => [
                "<?php\n\$a = curl_init('http://a.example.net/x');\ncurl_setopt(\$a, CURLOPT_URL, 'http://b.example.net/y');\n"
                . "curl_setopt_array(\$a, [CURLOPT_URL => 'http://c.example.net:8080', CURLOPT_TIMEOUT => 5]);\n",
                [2, 3, 4],
            ],
            'a userinfo password is stripped and the host still reports' => ["<?php\nfopen('http://svc:pw@billing.example.net:8443/charge', 'r');\n", [2]],
            ...self::bindingCases(),
            'guzzle base_uri and a PSR-7 request report'               => [
                "<?php\nuse GuzzleHttp\\Client;\nuse GuzzleHttp\\Psr7\\Request;\n\$c = new Client(['base_uri' => 'http://api.example.com/']);\n"
                . "\$r = new Request('GET', 'http://api.example.com/users');\n",
                [4, 5],
            ],
            'a promoted client property sends a class constant URL'    => [
                "<?php\nuse GuzzleHttp\\ClientInterface;\nfinal class Api {\n    private const BASE = 'http://api.example.com';\n"
                . "    public function __construct(private ClientInterface \$client) {}\n"
                . "    public function user(string \$id): void { \$this->client->get(self::BASE . '/users/' . \$id); }\n}\n",
                [6],
            ],
            'a typed parameter, a local client and request() report'   => [
                "<?php\nuse Symfony\\Contracts\\HttpClient\\HttpClientInterface;\nuse GuzzleHttp\\Client;\n"
                . "function a(HttpClientInterface \$http): void { \$http->request('GET', 'http://api.example.com/a'); }\n"
                . "function b(): void { \$client = new Client(); \$client->postAsync('http://api.example.com/b'); }\n",
                [4, 5],
            ],
            'a copied client reports and a copy cycle stays quiet'     => [
                "<?php\nuse GuzzleHttp\\Client;\nfunction f(): void { \$client = new Client(); \$copy = \$client; \$copy->get('http://api.example.com/a'); }\n"
                . "function g(): void { while (true) { \$next = \$current; \$current = \$next; \$current->get('http://api.example.com/b'); } }\n",
                [3],
            ],
            'facade and factory chains report'                         => [
                "<?php\nuse Illuminate\\Support\\Facades\\Http;\nuse Symfony\\Component\\HttpClient\\HttpClient;\n"
                . "Http::get('http://api.example.com/a');\nHttp::withToken('t')->timeout(5)->post('http://api.example.com/b');\n"
                . "HttpClient::create()->request('GET', 'http://api.example.com/c');\n",
                [4, 5, 6],
            ],
            'a local or file constant holding the URL reports'         => [
                "<?php\nconst FEED = 'http://feeds.example.org/rss';\nfunction f(): void { \$url = 'http://api.example.com/x'; file_get_contents(\$url); }\n"
                . "file_get_contents(FEED);\n",
                [3, 4],
            ],
            'a name that only starts like a loopback address reports'  => ["<?php\nfile_get_contents('http://127.example.com/x');\n", [2]],
            'interpolation after a closed host reports'                => ["<?php\nfunction f(string \$id): void { readfile(\"http://cdn.example.com/{\$id}.js\"); }\n", [2]],
            'loopback, link-local and metadata hosts stay quiet'       => [
                "<?php\nfile_get_contents('http://localhost:8080/health');\nfile_get_contents('http://127.0.0.1/x');\n"
                . "file_get_contents('http://[::1]:9000/');\nfile_get_contents('http://169.254.169.254/latest/meta-data/');\n"
                . "file_get_contents('http://metadata.google.internal/computeMetadata/v1/');\nfile_get_contents('http://app.localhost/');\n",
                [],
            ],
            'https, a built host and an open host stay quiet'          => [
                "<?php\nfunction f(string \$host): void {\n    file_get_contents('https://secure.example.com/');\n"
                . "    file_get_contents('http://' . \$host . '/x');\n    file_get_contents('http://api.' . \$host);\n"
                . "    file_get_contents(sprintf('http://%s/x', \$host));\n}\n",
                [],
            ],
            'a local that may hold another URL stays quiet'            => [
                "<?php\nfunction f(bool \$secure): void { \$url = 'http://api.example.com/x'; if (\$secure) { \$url = 'https://api.example.com/x'; } file_get_contents(\$url); }\n",
                [],
            ],
            'a URL in prose, a constant or a non-client get() stays quiet' => [
                "<?php\nconst NS = 'http://www.w3.org/2000/svg';\necho 'See http://example.com for details';\n"
                . "function f(\\ArrayObject \$cache, \$repository): void { \$cache->get('http://example.com/feed'); \$repository->get('http://example.com/x'); }\n",
                [],
            ],
        ];
    }

    /**
     * Cases where PHP binding determines which URL reaches the call.
     * @return array<string, array{string, list<int>}> - PHP source and its expected finding lines.
     */
    private static function bindingCases(): array
    {
        return [
            'named built-in arguments report' => [
                "<?php\ncurl_setopt(value: 'http://api.example.org/', option: CURLOPT_URL, handle: \$handle);\n"
                . "curl_setopt_array(options: [CURLOPT_URL => 'http://api.example.org/'], handle: \$handle);\n"
                . "file(filename: 'http://api.example.org/');\nget_headers(url: 'http://api.example.org/');\n",
                [2, 3, 4, 5],
            ],
            'the final options and literal URL determine the finding' => [
                "<?php\nnew \\GuzzleHttp\\Client(['base_uri' => 'http://api.example.org/', 'base_uri' => 'https://api.example.org/']);\n"
                . "new \\GuzzleHttp\\Client(['base_uri' => 'https://api.example.org/', 'base_uri' => 'http://api.example.org/']);\n"
                . "file_get_contents('http://api.example.org' . '/path');\nfile_get_contents('http://./path');\n",
                [3, 4],
            ],
            'namespace and function scope separate bindings' => [
                "<?php\nnamespace Docs { const FEED = 'http://api.example.org/'; }\n"
                . "namespace App {\n    const FEED = 'https://api.example.org/';\n    \\file_get_contents(FEED);\n"
                . "    \\file_get_contents(\\Docs\\FEED);\n"
                . "    function fetch() { \$client = new \\GuzzleHttp\\Client(); \$callback = function () { \$client = new \\ArrayObject(); }; \$client->get('http://api.example.org/'); }\n}\n",
                [6, 7],
            ],
        ];
    }

    /**
     * Checks the lines the rule reports for one source.
     *
     * @param string    $source - PHP source analysed as src/Inline.php.
     * @param list<int> $expectedLines - Lines that must report, in order.
     *
     * @return void - Asserts the reported lines.
     */
    #[DataProvider('sourceCases')]
    public function testReportsOnlyRemotePlaintextRequests(string $source, array $expectedLines): void
    {
        self::assertSame($expectedLines, array_map(static fn(Finding $finding): ?int => $finding->line, $this->findingsFor($source)));
    }

    /**
     * Checks the message and metadata name the host and sink, and never the URL's password.
     *
     * @return void - Asserts one finding's host, sink and message.
     */
    public function testFindingNamesHostAndSinkWithoutUserinfo(): void
    {
        $findings = $this->findingsFor("<?php\nfopen('http://svc:pw-sentinel@billing.example.net:8443/charge', 'r');\n");

        self::assertCount(1, $findings);
        self::assertSame(['host' => 'billing.example.net', 'sink' => 'fopen'], $findings[0]->metadata);
        self::assertStringNotContainsString('pw-sentinel', $findings[0]->message);
    }

    /**
     * Analyses one source with the default registry and keeps this rule's findings.
     *
     * @param string $source - PHP source.
     *
     * @return list<Finding> - Plaintext transport findings in report order.
     */
    private function findingsFor(string $source): array
    {
        $path = tempnam(sys_get_temp_dir(), 'gruff-plaintext-');
        self::assertIsString($path);
        file_put_contents($path, $source);

        try {
            $unit     = (new PhpFileParser())->parse(new SourceFile($path, 'src/Inline.php', SourceFile::TYPE_PHP));
            $registry = RuleRegistry::defaults();
            $findings = $registry->analyse([$unit], new RuleContext(__DIR__ . '/../../..', AnalysisConfig::fromRegistry($registry)));

            return array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->ruleId === PlaintextTransportLiteralRule::ID));
        } finally {
            unlink($path);
        }
    }
}

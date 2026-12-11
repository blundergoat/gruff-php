<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Rule\Security;

use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Engine\Source\SourceFile;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Rules\Security\TimingSafeComparisonRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers security.timing-safe-comparison: an HMAC, or a hash beside a secret-looking name, compared without constant time.
 * Each case is a whole file analysed with the default registry; quiet cases cover hash_equals(), constants, public hashes and checksums.
 */
final class TimingSafeComparisonRuleTest extends TestCase
{
    /**
     * Sources and the lines the rule must report in each.
     *
     * @return array<string, array{string, list<int>}> - PHP source and its expected finding lines, keyed by case name.
     */
    public static function sourceCases(): array
    {
        return [
            'an HMAC compared with === reports'                         => [
                "<?php\nfunction ok(string \$body, string \$given, string \$key): bool {\n    return hash_hmac('sha256', \$body, \$key) === \$given;\n}\n",
                [3],
            ],
            'a local holding an encoded HMAC reports with every operator' => [
                "<?php\nfunction ok(string \$body, string \$given, string \$key): bool {\n"
                . "    \$mac = base64_encode(hash_hmac('sha256', \$body, \$key, true));\n"
                . "    if (\$given == \$mac) { return true; }\n    if (\$mac != \$given) { return false; }\n    return \$given !== \$mac;\n}\n",
                [4, 5, 6],
            ],
            'strcmp() and strcasecmp() on an HMAC report'               => [
                "<?php\nfunction ok(string \$b, string \$g, string \$k): bool {\n    \$m = hash_hmac('sha1', \$b, \$k);\n"
                . "    return strcmp(\$m, \$g) === 0 || strcasecmp(\$g, \$m) === 0;\n}\n",
                [4, 4],
            ],
            ...self::bindingCases(),
            'a same-class helper returning an HMAC reports'             => [
                "<?php\nfinal class Hook {\n    public function ok(string \$b, string \$g): bool { return \$this->sign(\$b) === \$g; }\n"
                . "    private function sign(string \$b): string { \$d = hash_hmac('sha256', \$b, 'k'); return bin2hex(\$d); }\n}\n",
                [3],
            ],
            'a file function returning a MAC reports'                   => [
                "<?php\nfunction mac(string \$b): string { return sodium_crypto_auth(\$b, 'k'); }\n"
                . "function ok(string \$b, string \$g): bool { return mac(\$b) === \$g; }\n",
                [3],
            ],
            'a hash beside a secret word reports'                       => [
                "<?php\nfunction ok(array \$row, string \$given): bool {\n    if (md5(\$given) == \$row['password']) { return true; }\n"
                . "    return sha1(\$given) === \$_SERVER['HTTP_X_HUB_SIGNATURE'];\n}\n",
                [3, 4],
            ],
            'file-level code is its own scope and reports'              => [
                "<?php\n\$sig = hash_hmac('sha256', \$_POST['body'], 'k');\nif (\$sig === \$_GET['sig']) { echo 'ok'; }\n",
                [3],
            ],
            'hash_equals() and comparisons with constants stay quiet'   => [
                "<?php\nfunction ok(string \$b, string \$g, string \$k): bool {\n    \$m = hash_hmac('sha256', \$b, \$k);\n"
                . "    if (\$m === '') { return false; }\n    if (\$m === null || \$m === EMPTY_MAC || \$m === self::NONE) { return false; }\n"
                . "    return hash_equals(\$m, \$g);\n}\n",
                [],
            ],
            'a public hash without a secret word stays quiet'           => [
                "<?php\nfunction etag(string \$content, string \$etag, string \$token): bool {\n"
                . "    if (sha1(\$content) === \$etag) { return true; }\n    return hash('sha256', \$token) === \$etag;\n}\n",
                [],
            ],
            'a checksum algorithm beside a password stays quiet'        => [
                "<?php\nfunction same(string \$password, string \$storedPassword): bool {\n"
                . "    return hash('crc32c', \$password) !== \$storedPassword;\n}\n",
                [],
            ],
            'a name alone, another class method and a closure return stay quiet' => [
                "<?php\nfinal class Api {\n    public function ok(\$other, string \$signature, string \$given): bool {\n"
                . "        if (\$signature === \$given) { return true; }\n        if (\$other->sign(\$given) === \$given) { return true; }\n"
                . "        return \$this->wrapped() === \$given;\n    }\n"
                . "    private function wrapped(): \\Closure { return function () { return hash_hmac('sha256', 'a', 'k'); }; }\n}\n",
                [],
            ],
            'a digest assigned in another function stays quiet'         => [
                "<?php\nfunction a(): void { \$mac = hash_hmac('sha256', 'a', 'k'); }\nfunction b(string \$mac, string \$given): bool { return \$mac === \$given; }\n",
                [],
            ],
        ];
    }

    /**
     * Cases where PHP function resolution determines whether a digest is compared.
     * @return array<string, array{string, list<int>}> - PHP source and its expected finding lines.
     */
    private static function bindingCases(): array
    {
        return [
            'built-in aliases and named comparisons use the resolved function' => [
                "<?php\nnamespace App;\nuse function strcmp as compare;\nuse function App\\Codec\\format as hash_hmac;\n"
                . "function same(\$left, \$right) { return hash_hmac(\$left) === \$right; }\n"
                . "function digest(\$body, \$provided, \$key) { \$mac = \\hash_hmac('sha256', \$body, \$key); return compare(string2: \$provided, string1: \$mac); }\n",
                [6],
            ],
            'same-named helpers resolve within their own namespace' => [
                "<?php\nnamespace Signing { function label(\$body) { return \\hash_hmac('sha256', \$body, 'fixture'); } }\n"
                . "namespace Catalog {\nfunction label(\$body) { return \\strtoupper(\$body); }\n"
                . "function quiet(\$body, \$label) { return label(\$body) === \$label; }\n"
                . "function fires(\$body, \$label) { return \\Signing\\label(\$body) === \$label; }\n}\n",
                [6],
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
    public function testReportsOnlySecretDigestComparisons(string $source, array $expectedLines): void
    {
        self::assertSame($expectedLines, array_map(static fn(Finding $finding): ?int => $finding->line, $this->findingsFor($source)));
    }

    /**
     * Checks a finding's metadata names the comparison and the digest kind.
     *
     * @return void - Asserts the HMAC and hash findings' metadata.
     */
    public function testFindingNamesComparisonAndDigestKind(): void
    {
        $findings = $this->findingsFor(
            "<?php\nfunction ok(string \$b, string \$g, string \$k, array \$user): bool {\n"
            . "    return strcmp(hash_hmac('sha256', \$b, \$k), \$g) === 0 || md5(\$g) !== \$user['password'];\n}\n",
        );

        self::assertSame([['comparison' => 'strcmp', 'digest' => 'hmac'], ['comparison' => '!==', 'digest' => 'hash']], array_map(
            static fn(Finding $finding): array => $finding->metadata,
            $findings,
        ));
    }

    /**
     * Checks the remediation on a digest comparison used when the built-in comparator is unavailable.
     *
     * @return void - Asserts the warning still reports and gives a usable alternative.
     */
    public function testFallbackWarningOffersAConstantTimeAlternative(): void
    {
        $findings = $this->findingsFor(<<<'PHP'
<?php
function verify(string $body, string $provided, string $key): bool
{
    $expected = hash_hmac('sha256', $body, $key);
    if (function_exists('hash_equals')) {
        return hash_equals($expected, $provided);
    }
    return $expected === $provided;
}
PHP);

        self::assertCount(1, $findings);
        self::assertSame(8, $findings[0]->line);
        self::assertNotNull($findings[0]->remediation);
        self::assertStringContainsString('maintained constant-time comparison implementation', $findings[0]->remediation);
    }

    /**
     * Analyses one source with the default registry and keeps this rule's findings.
     *
     * @param string $source - PHP source.
     *
     * @return list<Finding> - Timing-safe comparison findings in report order.
     */
    private function findingsFor(string $source): array
    {
        $path = tempnam(sys_get_temp_dir(), 'gruff-timing-');
        self::assertIsString($path);
        file_put_contents($path, $source);

        try {
            $unit     = (new PhpFileParser())->parse(new SourceFile($path, 'src/Inline.php', SourceFile::TYPE_PHP));
            $registry = RuleRegistry::defaults();
            $findings = $registry->analyse([$unit], new RuleContext(__DIR__ . '/../../..', AnalysisConfig::fromRegistry($registry)));

            return array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->ruleId === TimingSafeComparisonRule::ID));
        } finally {
            unlink($path);
        }
    }
}

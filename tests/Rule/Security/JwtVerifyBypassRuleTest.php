<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Rule\Security;

use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Engine\Source\SourceFile;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Rules\Security\JwtVerifyBypassRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers security.jwt-verify-bypass: explicit no-verify modes, and decode-only calls whose token the function uses beyond logging.
 * Each case is a whole file analysed with the default registry; quiet cases cover verifying APIs, verified tokens and logging.
 */
final class JwtVerifyBypassRuleTest extends TestCase
{
    /**
     * Sources and the lines the rule must report in each.
     *
     * @return array<string, array{string, list<int>}> - PHP source and its expected finding lines, keyed by case name.
     */
    public static function sourceCases(): array
    {
        return [
            'JWT::decode() with a false verify flag reports'           => ["<?php\n\$claims = JWT::decode(\$_SERVER['HTTP_AUTHTOKEN'], 'k', false);\n", [2]],
            'a verify flag set false in one branch reports'            => [
                "<?php\nswitch (\$level) {\n    case 0: \$verify = false; break;\n    default: \$verify = true;\n}\n"
                . "\$claims = JWT::decode(\$token, \$key, \$verify);\n",
                [6],
            ],
            'unsecured signers and algorithms report'                  => [
                "<?php\nuse Lcobucci\\JWT\\Configuration;\nuse Lcobucci\\JWT\\Signer\\None;\nuse Jose\\Component\\Signature\\Algorithm\\None as JoseNone;\n"
                . "\$a = Configuration::forUnsecuredSigner();\n\$b = new None();\n\$c = new JoseNone();\n",
                [5, 6, 7],
            ],
            'namshi load() with unsecure tokens allowed reports'       => ["<?php\nuse Namshi\\JOSE\\SimpleJWS;\n\$jws = SimpleJWS::load(\$token, true);\n", [3]],
            'a parsed token whose claims are used reports'             => [
                "<?php\nuse Lcobucci\\JWT\\Token\\Parser;\nuse Lcobucci\\JWT\\Encoding\\JoseEncoder;\n"
                . "function user(string \$jwt): string {\n    \$parser = new Parser(new JoseEncoder());\n    \$token = \$parser->parse(\$jwt);\n"
                . "    return \$token->claims()->get('uid');\n}\n",
                [6],
            ],
            'a parsed token returned or chained straight away reports' => [
                "<?php\nuse Lcobucci\\JWT\\Configuration;\nfunction a(Configuration \$config, string \$jwt) { return \$config->parser()->parse(\$jwt); }\n"
                . "function b(Configuration \$config, string \$jwt) { return \$config->parser()->parse(\$jwt)->claims()->get('uid'); }\n",
                [3, 4],
            ],
            'a namshi token used without verify() reports'             => [
                "<?php\nuse Namshi\\JOSE\\JWS;\nfunction user(string \$jwt): array {\n    \$jws = JWS::load(\$jwt);\n    return \$jws->getPayload();\n}\n",
                [4],
            ],
            'verifying APIs stay quiet'                                => [
                "<?php\nuse Firebase\\JWT\\JWT;\nuse Firebase\\JWT\\Key;\n\$a = JWT::decode(\$token, new Key(\$key, 'HS256'));\n"
                . "\$b = JWT::decode(\$token, \$key, ['HS256']);\n\$c = JWT::decode(\$token, \$key, true);\n",
                [],
            ],
            'a token verified in the same function stays quiet'        => [
                "<?php\nuse Lcobucci\\JWT\\Configuration;\nuse Namshi\\JOSE\\JWS;\n"
                . "function a(Configuration \$config, string \$jwt): string {\n    \$token = \$config->parser()->parse(\$jwt);\n"
                . "    \$config->validator()->assert(\$token, ...\$config->validationConstraints());\n    return \$token->claims()->get('uid');\n}\n"
                . "function b(string \$jwt, \$key): array {\n    \$jws = JWS::load(\$jwt);\n    if (!\$jws->verify(\$key)) { throw new \\RuntimeException(); }\n"
                . "    return \$jws->getPayload();\n}\n",
                [],
            ],
            'a token passed only to logging stays quiet'               => [
                "<?php\nuse Lcobucci\\JWT\\Token\\Parser;\nuse Lcobucci\\JWT\\Encoding\\JoseEncoder;\n"
                . "function audit(string \$jwt, \$logger): void {\n    \$token = (new Parser(new JoseEncoder()))->parse(\$jwt);\n"
                . "    \$logger->info('token', ['sub' => \$token->claims()->get('sub')]);\n    error_log(\$token->toString());\n}\n",
                [],
            ],
            'validation has to govern claim use' => [
                "<?php\nuse Namshi\\JOSE\\JWS;\n"
                . "function checked(\$encoded, \$key) { \$token = JWS::load(\$encoded); if (\$token->verify(\$key)) { return \$token->getPayload(); } return []; }\n"
                . "function ignored(\$encoded, \$key) { \$token = JWS::load(\$encoded); \$token->verify(\$key); return \$token->getPayload(); }\n"
                . "function unrelated(\$config, \$encoded, \$form) { \$token = \$config->parser()->parse(\$encoded); \$form->validate(\$token); return \$token->claims(); }\n"
                . "function receiver(\$config, \$encoded) { \$token = \$config->parser()->parse(\$encoded); return \$token->info(); }\n",
                [4, 5, 6],
            ],
            'a validate() of something else still reports, another parse() stays quiet' => [
                "<?php\nuse Lcobucci\\JWT\\Token\\Parser;\nuse Lcobucci\\JWT\\Encoding\\JoseEncoder;\n"
                . "function a(string \$jwt, \$form): string {\n    \$token = (new Parser(new JoseEncoder()))->parse(\$jwt);\n"
                . "    \$form->validate(\$jwt);\n    return \$token->claims()->get('uid');\n}\n"
                . "function b(\$yaml, string \$text): array { \$doc = \$yaml->parse(\$text); return \$doc; }\n",
                [5],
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
    public function testReportsNoVerifyModesAndUnverifiedClaims(string $source, array $expectedLines): void
    {
        self::assertSame($expectedLines, array_map(static fn(Finding $finding): ?int => $finding->line, $this->findingsFor($source)));
    }

    /**
     * Checks the metadata names the API and the message says whether verification is off or skipped.
     *
     * @return void - Asserts both findings' metadata and message starts.
     */
    public function testFindingNamesTheApi(): void
    {
        $findings = $this->findingsFor(
            "<?php\nuse Lcobucci\\JWT\\Token\\Parser;\n\$a = JWT::decode(\$t, \$k, false);\n\$b = (new Parser(\$e))->parse(\$t);\necho \$b->claims()->get('uid');\n",
        );

        self::assertSame([['api' => 'JWT::decode() with verification off'], ['api' => 'Parser::parse()']], array_map(
            static fn(Finding $finding): array => $finding->metadata,
            $findings,
        ));
        self::assertStringStartsWith('JWT signature verification turned off', $findings[0]->message);
        self::assertStringStartsWith('JWT claims read without signature verification', $findings[1]->message);
    }

    /**
     * Analyses one source with the default registry and keeps this rule's findings.
     *
     * @param string $source - PHP source.
     *
     * @return list<Finding> - JWT verify-bypass findings in report order.
     */
    private function findingsFor(string $source): array
    {
        $path = tempnam(sys_get_temp_dir(), 'gruff-jwt-');
        self::assertIsString($path);
        file_put_contents($path, $source);

        try {
            $unit     = (new PhpFileParser())->parse(new SourceFile($path, 'src/Inline.php', SourceFile::TYPE_PHP));
            $registry = RuleRegistry::defaults();
            $findings = $registry->analyse([$unit], new RuleContext(__DIR__ . '/../../..', AnalysisConfig::fromRegistry($registry)));

            return array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->ruleId === JwtVerifyBypassRule::ID));
        } finally {
            unlink($path);
        }
    }
}

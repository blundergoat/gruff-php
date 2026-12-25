<?php

declare(strict_types=1);

namespace GruffPhp\Rules\SensitiveData;

use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\SourceTextRuleInterface;

/**
 * Flags PEM private-key headers in raw source so callers can locate and rotate committed key material.
 *
 * Heredocs, comments and fixtures are scanned; no complete key body is required.
 * Findings carry a fixed marker, never the matched header or key body, with warning severity and high confidence.
 */
final readonly class PrivateKeyRule implements SourceTextRuleInterface
{
    /**
     * Stable rule identifier for private key findings.
     */
    public const ID = 'sensitive-data.private-key';

    /**
     * Describes the private-key sensitive-data rule for the registry and reports.
     *
     * @return RuleDefinition - Rule metadata and defaults (warning severity, high confidence).
     */
    public function definition(): RuleDefinition
    {

        return new RuleDefinition(
            id:              self::ID,
            name:            'Private key material',
            pillar:          Pillar::SensitiveData,
            tier:            RuleTier::V01,
            defaultSeverity: Severity::Warning,
            confidence:      Confidence::High,
        );
    }

    /**
     * Reports each supported private-key armor header so users can review possible key material, unless the block holds no key.
     * The finding stores only the fixed marker; neither the header nor body reaches report metadata.
     *
     * @param AnalysisUnit $analysisUnit - Supplies raw source for the header scan.
     * @param RuleContext $ruleContext - Required by the rule interface; unused by this scanner.
     *
     * @return list<\GruffPhp\Results\Finding\Finding> - One finding per supported header, including in comments; empty when none match.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        // Fast pre-screen: files without a PEM BEGIN banner cannot hold a supported private-key header.
        if (!str_contains($analysisUnit->source, '-----BEGIN ')) {
            return [];
        }

        // Supported private-key armor headers identify report locations without capturing any key body.
        preg_match_all('/-----BEGIN (?:(?:RSA |DSA |EC |OPENSSH |ENCRYPTED )?PRIVATE KEY|PGP PRIVATE KEY BLOCK)-----/', $analysisUnit->source, $matches, PREG_OFFSET_CAPTURE);

        $findings = [];

        // Emit one finding per header match, pinning both line and column so multiple headers on one line remain distinct.
        foreach ($matches[0] as $match) {
            [$header, $offset] = $match;

            $bodyStart = $offset + strlen($header);

            // A mask, a placeholder or nothing at all in place of the body shows where a key goes and names no credential.
            if (self::isMasked($analysisUnit->source, $header, $bodyStart) || self::isWithoutKey($analysisUnit->source, $header, $bodyStart)) {
                continue;
            }

            $findings[] = SecretScannerHelper::findingAtOffset(
                analysisUnit:  $analysisUnit,
                ruleId:        self::ID,
                message:       'Private key block header detected; key body is redacted.',
                offset:        $offset,
                confidence:    Confidence::High,
                detector:      'private-key-header',
                displayMarker: SecretScannerHelper::categoryMarker('private-key'),
                remediation:   'Remove private keys from source and rotate the key if it was real.',
            );
        }

        return $findings;
    }

    /**
     * Checks whether a mask stands where the key should be: three or more dots, asterisks or capital X in a row.
     * Line breaks, written as `\n` or not, indentation and comment marks may stand beside it (FAMILY-CONTRACT.md section 5).
     *
     * @param string $source    - Whole file text.
     * @param string $header    - Matched header; the footer has the same label.
     * @param int    $bodyStart - Offset right after the header.
     *
     * @return bool - False for an empty body, for other text such as the first letters of a key, and when that footer does not follow.
     */
    private static function isMasked(string $source, string $header, int $bodyStart): bool
    {
        $body = substr($source, $bodyStart, strspn($source, " \t\r\n#/*.X\\nrt", $bodyStart));
        $rest = substr($source, $bodyStart + strlen($body), strlen($header));
        $text = str_replace(['\n', '\r', '\t'], ' ', $body);

        // Three mask characters in a row tell a mask from an empty body or a stray comment mark.
        $hasMask = preg_match('/\.{3}|\*{3}|X{3}/', $text) === 1;

        return $hasMask && strpbrk($text, '\nrt') === false && str_starts_with($rest, str_replace('BEGIN', 'END', $header));
    }

    /**
     * Checks whether nothing, or only a placeholder in angle brackets such as `<your key here>`, stands between the markers.
     * The placeholder is at most 60 plain characters, which is shorter than any key (FAMILY-CONTRACT.md section 5).
     *
     * @param string $source    - Whole file text.
     * @param string $header    - Matched header; the footer has the same label.
     * @param int    $bodyStart - Offset right after the header.
     *
     * @return bool - False for any other text, and when that footer does not follow, so a bare header keeps its finding.
     */
    private static function isWithoutKey(string $source, string $header, int $bodyStart): bool
    {
        // Line breaks, real, escaped or continued with a backslash, indentation, and the comment marks `#`, `/` and a leading `*`.
        $margin = '(?:[ \t\r#/]|\\\\(?:[nrt]|\r?\n)|\n(?:[ \t]*\*)?)*+';
        $footer = preg_quote(str_replace('BEGIN', 'END', $header), '~');

        // The body starts right at the offset: margin, at most one placeholder, margin, and then the footer.
        return preg_match("~\\G{$margin}(?:<[A-Za-z0-9 _.,'-]{1,60}>{$margin})?{$footer}~", $source, $matches, 0, $bodyStart) === 1;
    }
}

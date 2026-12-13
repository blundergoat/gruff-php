<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Command;

use GruffPhp\Cli\Command\FileScanRecord;
use GruffPhp\Engine\Analysis\RunDiagnostic;
use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers the bytes a scan worker sends its parent for one file.
 * Checks that every field of a finding and a diagnostic survives the round trip.
 * Checks that bytes which are not a whole, well-formed record are refused without a warning.
 */
final class FileScanRecordTest extends TestCase
{
    /**
     * Verify decoding rebuilds the position, findings, diagnostics, counts and rule calls that were encoded.
     *
     * @return void - Asserts the decoded record equals the encoded values, field for field.
     */
    public function testDecodeRebuildsWhatEncodeWrote(): void
    {
        $outcome = [
            'findings' => [
                new Finding(
                    ruleId:           'docs.example',
                    message:          "A byte that is not UTF-8: \xC5",
                    filePath:         'src/Example.php',
                    line:             12,
                    severity:         Severity::Error,
                    pillar:           Pillar::Documentation,
                    tier:             RuleTier::V01,
                    confidence:       Confidence::Low,
                    endLine:          14,
                    column:           3,
                    symbol:           'Example::run',
                    remediation:      'Describe the example.',
                    secondaryPillars: [Pillar::Security, Pillar::Naming],
                    metadata:         ['names' => ['first', 'second'], 'ratio' => 0.5, 'isExample' => true, 'missing' => null, 'count' => 3],
                ),
                new Finding('docs.bare', 'No optional fields', 'README.md', null, Severity::Advisory, Pillar::Documentation, RuleTier::V01, Confidence::High),
            ],
            'diagnostics' => [
                new RunDiagnostic('parse-error', 'Syntax error', 'src/Example.php', 7),
                new RunDiagnostic('bounded-deep-scan', 'Too large', 'src/Example.php', null, 'src', false),
            ],
            'parsed' => 1,
            'evaluated' => 0,
        ];
        $ruleCalls = [['docs.example', 1200], ['docs.bare', 0]];

        $decoded = FileScanRecord::decode(FileScanRecord::encode(41, $outcome, $ruleCalls));

        self::assertEquals(['position' => 41, 'outcome' => $outcome, 'ruleCalls' => $ruleCalls], $decoded);
    }

    /**
     * Verify bytes that are not a well-formed record decode to null.
     *
     * @param string $payload - Bytes a worker would never write.
     *
     * @return void - Asserts null; a PHP warning raised while decoding fails the test.
     */
    #[DataProvider('damagedPayloadProvider')]
    public function testDecodeRefusesBytesThatAreNotARecord(string $payload): void
    {
        self::assertNull(FileScanRecord::decode($payload));
    }

    /**
     * Supplies payloads that differ from a real record in one way each.
     *
     * @return array<string, array{string}> - Payload bytes by case name.
     */
    public static function damagedPayloadProvider(): array
    {
        $finding = ['ruleId' => 'docs.example', 'message' => '', 'file' => 'a.php', 'severity' => 'warning', 'pillar' => 'documentation', 'tier' => 'v0.1', 'confidence' => 'high'];

        return [
            'bytes that were never serialised' => ['not a record'],
            'a record cut short' => [substr(serialize([0, [], [], 1, 1, []]), 0, 12)],
            'a value that is not an array' => [serialize('text')],
            'a position that is not a number' => [serialize(['0', [], [], 1, 1, []])],
            'a missing rule-calls slot' => [serialize([0, [], [], 1, 1])],
            'a count that is not a number' => [serialize([0, [], [], true, 1, []])],
            'a finding with an unknown severity' => [serialize([0, [['severity' => 'fatal'] + $finding], [], 1, 1, []])],
            'a finding that is not an array' => [serialize([0, ['docs.example'], [], 1, 1, []])],
            'a diagnostic without a message' => [serialize([0, [], [['parse-error']], 1, 1, []])],
            'a diagnostic with a text line' => [serialize([0, [], [['parse-error', 'Syntax error', 'a.php', '7', null, true]], 1, 1, []])],
            'a rule call without a duration' => [serialize([0, [], [], 1, 1, [['docs.example']]])],
            'a serialised object' => [serialize([0, [new RunDiagnostic('parse-error', 'x')], [], 1, 1, []])],
        ];
    }
}

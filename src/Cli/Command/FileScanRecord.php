<?php

declare(strict_types=1);

namespace GruffPhp\Cli\Command;

use GruffPhp\Engine\Analysis\RunDiagnostic;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Rules\DeadCode\TraitMemberUsage;
use ValueError;

/**
 * Turns one file's scan result into the bytes a scan worker sends to its parent, and back.
 *
 * The record carries scalar values, nulls and arrays. The parent disables object deserialisation and rebuilds the findings and diagnostics itself.
 * An unreadable record is dropped so the parent can retry the file from source.
 *
 * @phpstan-import-type FileScanOutcome from StreamedFileScanner
 * @phpstan-import-type MemberFact from TraitMemberUsage
 * @phpstan-type RuleCalls list<array{0: string, 1: int}>
 * @phpstan-type DecodedRecord array{position: int, outcome: FileScanOutcome, ruleCalls: RuleCalls}
 */
final class FileScanRecord
{
    /**
     * Serialises one file's outcome with its place in the file list and the rule calls timed while analysing it.
     *
     * @param int             $position  - The file's index in the scan's file list.
     * @param FileScanOutcome $outcome   - The file's findings, diagnostics, coverage counts and optional trait references and candidates.
     * @param RuleCalls       $ruleCalls - Rule ID and elapsed nanoseconds of each timed call. Empty when timings are off.
     *
     * @return string - Binary record for the parent. Decoding omits the optional trait member list when it is empty.
     */
    public static function encode(int $position, array $outcome, array $ruleCalls): string
    {
        return serialize([
            $position,
            array_map(self::findingFields(...), $outcome['findings']),
            array_map(self::diagnosticFields(...), $outcome['diagnostics']),
            $outcome['parsed'],
            $outcome['evaluated'],
            $ruleCalls,
            $outcome['traitMembers'] ?? [],
        ]);
    }

    /**
     * Rebuilds the outcome a worker encoded.
     *
     * @param string $payload - Bytes encode() returned.
     *
     * @return DecodedRecord|null - The file's position, outcome and rule calls, or null when the record cannot be decoded.
     */
    public static function decode(string $payload): ?array
    {
        // Bytes that are not serialised data raise a warning, which must not be printed into the report.
        set_error_handler(static fn (): bool => true);

        try {
            $record = unserialize($payload, ['allowed_classes' => false]);
        } finally {
            restore_error_handler();
        }

        if (!is_array($record)) {
            return null;
        }

        $position     = $record[0] ?? null;
        $findings     = self::findings($record[1] ?? null);
        $diagnostics  = self::diagnostics($record[2] ?? null);
        $parsed       = $record[3] ?? null;
        $evaluated    = $record[4] ?? null;
        $ruleCalls    = self::ruleCalls($record[5] ?? null);
        $traitMembers = self::traitMembers($record[6] ?? null);

        // A malformed section makes the entire result unusable, so the parent retries the file instead of keeping a partial report.
        if (!is_int($position) || !is_int($parsed) || !is_int($evaluated)
            || $findings === null || $diagnostics === null || $ruleCalls === null || $traitMembers === null) {
            return null;
        }

        $outcome = ['findings' => $findings, 'diagnostics' => $diagnostics, 'parsed' => $parsed, 'evaluated' => $evaluated];
        if ($traitMembers !== []) {
            $outcome['traitMembers'] = $traitMembers;
        }
        return [
            'position' => $position,
            'outcome' => $outcome,
            'ruleCalls' => $ruleCalls,
        ];
    }

    /**
     * A null `finding` marks a consumer reference. A missing `finding` key makes the record incomplete.
     *
     * @param mixed $encoded - Trait references and candidate fingerprints from the worker.
     *
     * @return list<MemberFact>|null - Empty if the file contributed no facts, or null if the parent must rescan the file.
     */
    private static function traitMembers(mixed $encoded): ?array
    {
        if (!is_array($encoded)) {
            return null;
        }
        $facts = [];
        foreach ($encoded as $fact) {
            if (!is_array($fact) || !is_string($fact['trait'] ?? null) || !is_string($fact['member'] ?? null)
                || !array_key_exists('finding', $fact) || ($fact['finding'] !== null && !is_string($fact['finding']))) {
                return null;
            }
            $facts[] = ['trait' => $fact['trait'], 'member' => $fact['member'], 'finding' => $fact['finding']];
        }
        return $facts;
    }

    /**
     * Lists a finding's fields under the names Finding::fromArray() reads, with each enum as its string value.
     *
     * Finding::toArray() would also hash the finding twice, which the parent has no use for.
     *
     * @param Finding $finding - Finding a rule reported in the worker.
     *
     * @return array<string, mixed> - The fields that rebuild an equal finding.
     */
    private static function findingFields(Finding $finding): array
    {
        return [
            'ruleId' => $finding->ruleId,
            'message' => $finding->message,
            'file' => $finding->filePath,
            'line' => $finding->line,
            'severity' => $finding->severity->value,
            'pillar' => $finding->pillar->value,
            'tier' => $finding->tier->value,
            'confidence' => $finding->confidence->value,
            'endLine' => $finding->endLine,
            'column' => $finding->column,
            'symbol' => $finding->symbol,
            'remediation' => $finding->remediation,
            'secondaryPillars' => array_map(static fn (Pillar $pillar): string => $pillar->value, $finding->secondaryPillars),
            'metadata' => $finding->metadata,
        ];
    }

    /**
     * Rebuilds the findings of one record.
     *
     * @param mixed $encodedFindings - What the record holds in its findings slot.
     *
     * @return list<Finding>|null - Restored findings, or null if the slot or an entry is invalid.
     */
    private static function findings(mixed $encodedFindings): ?array
    {
        // The slot must hold a list of field arrays.
        if (!is_array($encodedFindings)) {
            return null;
        }

        $findings = [];

        foreach ($encodedFindings as $fields) {
            // A finding travels as an array of named fields.
            if (!is_array($fields)) {
                return null;
            }

            try {
                /** @var array<string, mixed> $fields - Named finding fields. Finding::fromArray normalises these values and validates enums. */
                $findings[] = Finding::fromArray($fields);
            } catch (ValueError) {
                // An unknown enum value prevents rebuilding the finding. Reject the record so the parent retries the file.
                return null;
            }
        }

        return $findings;
    }

    /**
     * Lists a run diagnostic's fields in constructor order.
     *
     * @param RunDiagnostic $diagnostic - Diagnostic the worker raised for a file.
     *
     * @return array{0: string, 1: string, 2: string|null, 3: int|null, 4: string|null, 5: bool} - The fields that rebuild an equal diagnostic.
     */
    private static function diagnosticFields(RunDiagnostic $diagnostic): array
    {
        return [$diagnostic->type, $diagnostic->message, $diagnostic->filePath, $diagnostic->line, $diagnostic->path, $diagnostic->isFatal];
    }

    /**
     * Rebuilds the run diagnostics of one record.
     *
     * @param mixed $encodedDiagnostics - What the record holds in its diagnostics slot.
     *
     * @return list<RunDiagnostic>|null - Diagnostics equal to the ones the worker raised; null when an entry is not a diagnostic's fields.
     */
    private static function diagnostics(mixed $encodedDiagnostics): ?array
    {
        // The slot must hold a list of field arrays.
        if (!is_array($encodedDiagnostics)) {
            return null;
        }

        $diagnostics = [];

        foreach ($encodedDiagnostics as $fields) {
            $fields = is_array($fields) ? $fields : [];

            [$type, $message, $filePath, $line, $path, $isFatal] = [...array_values($fields), null, null, null, null, null, null];

            // The optional fields may be null; any other type mismatch means this is not a diagnostic.
            if (!is_string($type)
                || !is_string($message)
                || !is_bool($isFatal)
                || !($filePath === null || is_string($filePath))
                || !($line === null || is_int($line))
                || !($path === null || is_string($path))
            ) {
                return null;
            }

            $diagnostics[] = new RunDiagnostic($type, $message, $filePath, $line, $path, $isFatal);
        }

        return $diagnostics;
    }

    /**
     * Checks the timed rule calls of one record.
     *
     * @param mixed $encodedCalls - What the record holds in its rule-calls slot.
     *
     * @return RuleCalls|null - Rule ID and elapsed nanoseconds of each call; null when an entry is not such a pair.
     */
    private static function ruleCalls(mixed $encodedCalls): ?array
    {
        // The slot must hold a list of pairs.
        if (!is_array($encodedCalls)) {
            return null;
        }

        $ruleCalls = [];

        foreach ($encodedCalls as $call) {
            $ruleId     = is_array($call) ? $call[0] ?? null : null;
            $durationNs = is_array($call) ? $call[1] ?? null : null;

            // Each call is a rule ID with a whole number of nanoseconds.
            if (!is_string($ruleId) || !is_int($durationNs)) {
                return null;
            }

            $ruleCalls[] = [$ruleId, $durationNs];
        }

        return $ruleCalls;
    }
}

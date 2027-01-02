<?php

declare(strict_types=1);

namespace GruffPhp\Cli;

use JsonException;

/**
 * Answers the hook's `--capabilities` probe. It must not use another gruff-php or vendor class, because the launcher loads it before the autoloader.
 */
final class HookCapabilities
{
    /**
     * Contract version advertised in every hook payload and capability probe.
     */
    public const CONTRACT_VERSION = 'gruff.hook.v2';

    /**
     * Release version, which Application::VERSION repeats to every other caller.
     */
    public const ANALYZER_VERSION = '0.9.0';

    /**
     * Encodes the probe's answer as the hook command prints it.
     *
     * @return string - Pretty-printed JSON with a final line break.
     * @throws JsonException - When the payload cannot be encoded.
     */
    public static function json(): string
    {
        return json_encode(self::payload(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . PHP_EOL;
    }

    /**
     * Answers a `--capabilities` probe so a caller can check the contract version and features before a real run.
     *
     * @return array<string, mixed> - JSON-ready capabilities payload for the `--capabilities` probe.
     */
    public static function payload(): array
    {
        return [
            'contractVersion' => self::CONTRACT_VERSION,
            'analyzer' => [
                'name' => 'gruff-php',
                'version' => self::ANALYZER_VERSION,
            ],
            'supports' => [
                'baseline' => true,
                'baselineV3' => true,
                'changedRanges' => true,
                'confidenceGate' => true,
                'deepScanBudget' => true,
                'diagnostics' => true,
                'diff' => true,
                'ignoreReport' => true,
                'metadata' => true,
                'newOnly' => true,
                'scopeField' => true,
                'sizeBandCrossings' => true,
                'stableIdentity' => true,
            ],
            'flags' => [
                'baseline' => '--baseline',
                'changedRanges' => '--changed-ranges',
                'deepScanBudget' => '--deep-scan-budget',
                'diff' => '--diff',
                'failOnDiagnostics' => '--fail-on-diagnostics',
                'minConfidence' => '--min-confidence',
                'sizeBandCrossings' => '--report-size-crossings',
            ],
            'flagOrder' => 'any',
        ];
    }
}

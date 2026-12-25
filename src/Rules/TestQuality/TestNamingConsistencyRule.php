<?php

declare(strict_types=1);

namespace GruffPhp\Rules\TestQuality;

use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Rules\Shared\NodeIndex;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use PhpParser\Node\Stmt;

/**
 * Flags a PHPUnit test method whose name matches a low-signal pattern (`testFooWorks`, `testFoo2`), so a reviewer sees
 * names that read poorly in reports. Runs per class; the poor-name patterns are tunable. Advisory, high confidence.
 * A name that matches a shipped pattern is kept quiet when its ending says something, as in `testDecodesUtf8`.
 * A class that mixes camelCase and snake_case tests is left to `naming.test-naming-consistency` (FAMILY-CONTRACT.md section 13c).
 */
final readonly class TestNamingConsistencyRule implements RuleInterface
{
    /**
     * Stable identifier for the test naming consistency rule.
     */
    public const ID = 'test-quality.naming-consistency';

    /**
     * Default patterns that identify low-signal test names.
     */
    private const DEFAULT_POOR_NAME_PATTERNS = [
        '/^test[A-Z][A-Za-z]*(?:Works|Basic|Simple|Test)$/',
        '/^test[A-Z][A-Za-z]*\d+$/',
    ];

    /**
     * Describes the test-naming-consistency rule for the registry and reports.
     *
     * @return RuleDefinition - Rule metadata, defaults, and options.
     */
    public function definition(): RuleDefinition
    {
        // Advisory by default: naming style is a convention, so the poor-name patterns ship as a tunable option.
        return new RuleDefinition(
            id:              self::ID,
            name:            'Test naming consistency',
            pillar:          Pillar::TestQuality,
            tier:            RuleTier::V01,
            defaultSeverity: Severity::Advisory,
            confidence:      Confidence::High,
            defaultOptions:  ['poorNamePatterns' => self::DEFAULT_POOR_NAME_PATTERNS],
        );
    }

    /**
     * Reports weakly descriptive test names.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit to inspect.
     * @param RuleContext  $ruleContext - Supplies the configured poorNamePatterns regexes.
     *
     * @return list<Finding> - One finding per poor test name.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $findings = [];
        $patterns = $ruleContext->settingsFor($this->definition())->stringListOption('poorNamePatterns');


        foreach (NodeIndex::nodesOf($analysisUnit, Stmt\Class_::class) as $class) {
            $className = $class->name?->toString() ?? sprintf('anonymous@%d', $class->getStartLine());
            $names     = [];
            // Drop leading zeros, because `testParse02` follows `testParse01` just as `testParse2` follows `testParse1`.
            foreach ($class->getMethods() as $method) {
                $names[(string)preg_replace('/(?<!\d)0+(?=\d+$)/', '', $method->name->toString())] = true;
            }


            foreach ($class->getMethods() as $method) {

                if (!TestQualityNodeHelper::isTestMethod($method)) {
                    continue;
                }

                $methodName     = $method->name->toString();
                $matchedPattern = $this->matchPoorNamePattern($methodName, $patterns);
                $isShipped      = in_array($matchedPattern, self::DEFAULT_POOR_NAME_PATTERNS, true);
                if ($matchedPattern !== null && !($isShipped && $this->hasInformativeEnding($methodName, $names))) {
                    $findings[] = new Finding(
                        ruleId:      self::ID,
                        message:     sprintf('%s::%s() has a poorly descriptive test name (matches %s).', $className, $methodName, $matchedPattern),
                        filePath:    $analysisUnit->file->displayPath,
                        line:        $method->getStartLine(),
                        severity:    Severity::Advisory,
                        pillar:      Pillar::TestQuality,
                        tier:        RuleTier::V01,
                        confidence:  Confidence::High,
                        symbol:      sprintf('%s::%s()', $className, $methodName),
                        remediation: 'Rename the test to describe the scenario and expected behaviour rather than a generic suffix or numeric counter.',
                        metadata:    ['variant' => 'poor-name', 'pattern' => $matchedPattern],
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * Tells an ending that carries meaning from a counter or filler word.
     * `testDecodesUtf8` names an encoding and `testStopsAfterFailedTest` ends in a noun. `testParse2` beside `testParse` only counts.
     *
     * @param string              $methodName - Test name that matches a shipped pattern.
     * @param array<string, true> $names      - Every method name in the class without leading zeros, to find the rest of a numbered series.
     *
     * @return bool - False for `Works`, `Basic`, `Simple`, a bare ticket number, and a number that only counts.
     */
    private function hasInformativeEnding(string $methodName, array $names): bool
    {
        // Split the trailing number from the words before it; a name without one is judged on its last word.
        if (preg_match('/^(.*?)(\d+)$/', $methodName, $parts) !== 1) {
            return str_ends_with($methodName, 'Test');
        }

        [, $stem, $digits] = $parts;
        // A bare ticket number, as in `testIssue1234` or `testPhpBug77007`, leaves the reader to look up what broke.
        if (preg_match('/^test(?:php)?(?:issue|bug|ticket|gh|pr|case)$/i', $stem) === 1) {
            return false;
        }

        $first = (int)$digits;
        while ($first > 1 && isset($names[$stem . ($first - 1)])) {
            $first--;
        }
        // Counting starts at 1, or at 2 beside the name without a number.
        $isCounter = $first === 1 || ($first === 2 && isset($names[$stem]));

        // `testAcceptsIpV4` and `testAcceptsIpV6` number versions, not tests.
        return !$isCounter || str_ends_with($stem, 'V');
    }

    /**
     * Returns the first configured poor-name pattern the method name matches, or null.
     *
     * @param string       $methodName - Full test method name including the `test` prefix, matched as-is.
     * @param list<string> $patterns - Configured regexes flagging low-signal names; first match wins.
     *
     * @return string|null - Matching poor-name pattern, or null when none match.
     */
    private function matchPoorNamePattern(string $methodName, array $patterns): ?string
    {
        foreach ($patterns as $pattern) {
            if ($this->isPatternMatch($pattern, $methodName)) {
                // Surface the offending regex so the finding can name which rule the test name tripped.
                return $pattern;
            }
        }

        return null;
    }

    /**
     * Reports whether a user-configured regex safely matches a method name.
     *
     * @param string $pattern - User-configured regex with delimiters; an invalid pattern matches nothing, not errors.
     * @param string $methodName - Test method name to test the pattern against.
     *
     * @return bool - True when the pattern matches.
     */
    private function isPatternMatch(string $pattern, string $methodName): bool
    {
        set_error_handler(static fn (): bool => true);

        try {
            // Apply the configured test-name regex while suppressing invalid-pattern warnings.
            return preg_match($pattern, $methodName) === 1;
        } finally {
            restore_error_handler();
        }
    }

}

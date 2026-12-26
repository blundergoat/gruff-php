<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Size;

use GruffPhp\Engine\Config\SeverityThreshold;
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
use PhpParser\Node;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;

/**
 * Reports methods, named functions and closures whose code-line count exceeds the configured limit.
 *
 * Counts each line of code or data across the declaration's span, so multiline code and data count every line.
 * Blank, comment-only and attribute-only lines are not counted.
 * The default threshold is 100 lines; lower-band findings are advisory under LimitBand.
 */
final readonly class MethodLengthRule implements RuleInterface
{
    /**
     * Stable rule identifier for method length findings.
     */
    public const ID = 'size.method-length';

    /**
     * Describes the method-length rule for the registry and reports.
     *
     * @return RuleDefinition - Rule metadata and thresholds.
     */
    public function definition(): RuleDefinition
    {
        return new RuleDefinition(
            id:                self::ID,
            name:              'Method length',
            pillar:            Pillar::Size,
            tier:              RuleTier::V01,
            defaultSeverity:   Severity::Error,
            confidence:        Confidence::High,
            description:       'Method length in code lines, excluding blank, comment-only and attribute-only lines',
            severityThreshold: new SeverityThreshold(100, Severity::Error),
        );
    }

    /**
     * Reports methods, functions and closures that exceed the code-line limit.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit containing the callable bodies to measure.
     * @param RuleContext $ruleContext - Supplies the effective thresholds for this rule.
     *
     * @return list<Finding> - One finding per measured callable above its limit; empty when none qualify.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $definition = $this->definition();
        $settings   = $ruleContext->settingsFor($definition);

        $nodes = NodeIndex::nodesOfAny($analysisUnit, [ClassMethod::class, Function_::class, Closure::class]);

        $findings = [];


        foreach ($nodes as $node) {

            if (!$node instanceof ClassMethod && !$node instanceof Function_ && !$node instanceof Closure) {
                continue;
            }

            $startLine = $node->getStartLine();
            $endLine   = $node->getEndLine();

            // A callable without a source span cannot anchor a finding, so leave it unreported.
            if ($startLine < 0 || $endLine < 0) {
                continue;
            }

            $length         = SubstantiveLineCounter::countRange($analysisUnit, $startLine, $endLine);
            $thresholdMatch = $settings->highValueThresholdMatch($length);


            if ($thresholdMatch === null) {
                continue;
            }

            $symbol = $this->resolveSymbol($node);

            $band = LimitBand::of($length, $settings->lowestHighValueThreshold());

            $findings[] = new Finding(
                ruleId:  $definition->id,
                message: sprintf(
                    '%s is %d lines, above the %s threshold of %s.',
                    $symbol,
                    $length,
                    $thresholdMatch->severity->value,
                    $this->formatNumber($thresholdMatch->threshold),
                ),
                filePath:         $analysisUnit->file->displayPath,
                line:             $startLine,
                severity:         LimitBand::severity($band, $thresholdMatch->severity),
                pillar:           $definition->pillar,
                tier:             $definition->tier,
                confidence:       $definition->confidence,
                endLine:          $endLine,
                symbol:           $symbol,
                remediation:      LimitBand::advice($band, LimitBand::LOWER_METHOD, LimitBand::SPLIT_METHOD),
                secondaryPillars: $definition->secondaryPillars,
                metadata:         [
                    'lines' => $length,
                    'threshold' => $thresholdMatch->threshold,
                    'thresholdType' => $thresholdMatch->severity->value,
                    LimitBand::KEY => $band,
                ],
            );
        }

        return $findings;
    }

    /**
     * Places each method and named function among those in the file that share its symbol, including the ones below the limit.
     * A name can repeat inside separate conditions or anonymous classes. Closures have no name, so they are left out.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file whose callables are counted.
     *
     * @return array<string, array<int, array{int, int}>> - Position and total by symbol and start line. Two of one name on a line get none.
     */
    public function namesakePositions(AnalysisUnit $analysisUnit): array
    {
        $linesBySymbol = [];
        foreach (NodeIndex::nodesOfAny($analysisUnit, [ClassMethod::class, Function_::class]) as $node) {
            $linesBySymbol[$this->resolveSymbol($node)][] = $node->getStartLine();
        }

        $positions = [];
        foreach ($linesBySymbol as $symbol => $lines) {
            sort($lines);
            foreach ($lines as $index => $line) {
                if (count(array_keys($lines, $line, true)) === 1) {
                    $positions[$symbol][$line] = [$index + 1, count($lines)];
                }
            }
        }

        return $positions;
    }

    /**
     * Builds a display symbol for a callable node (Class::method(), function(), or Closure@line).
     *
     * @param Node $node - Callable node (method, function, or closure) to render as a finding symbol.
     *
     * @return string - Callable display symbol.
     */
    private function resolveSymbol(Node $node): string
    {

        if ($node instanceof ClassMethod) {
            $parent    = $node->getAttribute('parent');
            $className = $parent instanceof Node\Stmt\Class_
                || $parent instanceof Node\Stmt\Trait_
                || $parent instanceof Node\Stmt\Enum_
                ? ($parent->name?->toString() ?? 'class@anonymous')
                : null;

            // Anonymous classes use class@anonymous; a missing or unsupported parent leaves the method unqualified.
            return $className !== null
                ? sprintf('%s::%s()', $className, $node->name->toString())
                : $node->name->toString() . '()';
        }

        if ($node instanceof Function_) {

            return $node->name->toString() . '()';
        }

        // Closures have no name, so anchor them to their start line for the reader.
        return sprintf('Closure@%d', $node->getStartLine());
    }

    /**
     * Formats a threshold number for the message, dropping a whole number's ".0" tail.
     *
     * @param int|float $number - Threshold value to render; whole values are shown without a trailing decimal.
     *
     * @return string - Human-readable threshold value with fractional values preserved and whole values stripped.
     */
    private function formatNumber(int|float $number): string
    {

        if (is_float($number) && floor($number) !== $number) {
            return (string) $number;
        }

        return (string) (int) $number;
    }
}

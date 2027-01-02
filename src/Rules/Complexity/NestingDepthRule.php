<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Complexity;

use GruffPhp\Engine\Config\SeverityThreshold;
use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Rules\Size\LimitBand;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Engine\Parser\SyntaxTree;
use GruffPhp\Rules\Shared\NodeIndex;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use GruffPhp\Rules\Shared\StmtChildBlock;
use GruffPhp\Rules\Shared\StmtChildVisitor;
use PhpParser\Node;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;

/**
 * Flags functions and methods whose deeply nested control flow is hard to follow.
 *
 * Measures nested ifs, loops, switches and closures; try and finally bodies do not add a level.
 * The default limit is 4 with error severity; findings below 1.5 times the active limit are advisory.
 *
 * Findings advise against adding to the method or recommend simplifying its execution path.
 */
final readonly class NestingDepthRule implements RuleInterface
{
    /**
     * Stable rule identifier for nesting depth findings.
     */
    public const ID = 'complexity.nesting-depth';

    /**
     * Node classes that can add a level. A body without any of them has depth zero.
     */
    private const NESTING = [
        Stmt\If_::class => true,
        Stmt\Switch_::class => true,
        Stmt\For_::class => true,
        Stmt\Foreach_::class => true,
        Stmt\While_::class => true,
        Stmt\Do_::class => true,
        Stmt\TryCatch::class => true,
        Closure::class => true,
    ];

    /**
     * Describes the nesting-depth rule for the registry and reports.
     *
     * @return RuleDefinition - Rule metadata and default thresholds.
     */
    public function definition(): RuleDefinition
    {
        return new RuleDefinition(
            id:                self::ID,
            name:              'Maximum nesting depth',
            pillar:            Pillar::Complexity,
            tier:              RuleTier::V01,
            defaultSeverity:   Severity::Error,
            confidence:        Confidence::High,
            severityThreshold: new SeverityThreshold(4, Severity::Error),
        );
    }

    /**
     * Reports each function-like node whose deepest nesting exceeds the configured maximum.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit to inspect.
     * @param RuleContext  $ruleContext - Supplies the configured depth thresholds; a callable below every threshold is not reported.
     *
     * @return list<Finding> - Nesting-depth findings for the analysed unit.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $definition = $this->definition();
        $settings   = $ruleContext->settingsFor($definition);

        $nodes = NodeIndex::nodesOfAny($analysisUnit, [ClassMethod::class, Function_::class]);

        $findings = [];


        foreach ($nodes as $node) {
            /** @var ClassMethod|Function_ $node - The NodeIndex query selects only methods and functions. */
            // An abstract or bodyless declaration has nothing to measure.
            if (!FunctionComplexity::hasExecutableBody($node)) {
                continue;
            }

            $maxDepth       = self::computeMaximumNestingDepth($node);
            $thresholdMatch = $settings->highValueThresholdMatch($maxDepth);


            if ($thresholdMatch === null) {
                continue;
            }

            $symbol = FunctionComplexity::resolveSymbol($node);

            $band = LimitBand::of($maxDepth, $settings->lowestHighValueThreshold());

            $findings[] = new Finding(
                ruleId:  $definition->id,
                message: sprintf(
                    '%s has a maximum nesting depth of %d, above the %s threshold of %s.',
                    $symbol,
                    $maxDepth,
                    $thresholdMatch->severity->value,
                    self::formatNumber($thresholdMatch->threshold),
                ),
                filePath:         $analysisUnit->file->displayPath,
                line:             $node->getStartLine(),
                severity:         LimitBand::severity($band, $thresholdMatch->severity),
                pillar:           $definition->pillar,
                tier:             $definition->tier,
                confidence:       $definition->confidence,
                endLine:          $node->getEndLine() > 0 ? $node->getEndLine() : null,
                symbol:           $symbol,
                remediation:      LimitBand::advice($band, LimitBand::LOWER_METHOD, LimitBand::SIMPLIFY_PATH),
                secondaryPillars: $definition->secondaryPillars,
                metadata:         [
                    'depth' => $maxDepth,
                    'threshold' => $thresholdMatch->threshold,
                    'thresholdType' => $thresholdMatch->severity->value,
                    LimitBand::KEY => $band,
                ],
            );
        }

        return $findings;
    }

    /**
     * Computes the deepest control-flow nesting level inside one function-like node.
     *
     * @param ClassMethod|Function_ $node - Function-like node whose body is measured.
     *
     * @return int - The maximum nesting depth inside the function-like node.
     */
    public static function computeMaximumNestingDepth(Node $node): int
    {
        $counts = NodeIndex::bodyCounts($node);
        // Only control flow and closures add depth, so straight-line code needs no walk.
        if ($counts !== [] && array_intersect_key(self::NESTING, $counts) === []) {
            return 0;
        }

        return self::walkStatements($node->stmts ?? [], 0, $counts === [] || isset($counts[Closure::class]));
    }

    /**
     * Returns the deepest nesting any statement in a list reaches, from the list's own depth.
     *
     * @param array<Node> $stmts - Statements to measure in sequence.
     * @param int         $depth - Nesting depth this statement list sits at.
     * @param bool        $hasClosures - Whether this body needs a search for nested closures.
     *
     * @return int - The maximum nesting depth inside the statement list.
     */
    private static function walkStatements(array $stmts, int $depth, bool $hasClosures): int
    {
        $maximumDepth = $depth;


        foreach ($stmts as $stmt) {
            $maximumDepth = max($maximumDepth, self::walkNode($stmt, $depth, $hasClosures));
        }

        return $maximumDepth;
    }

    /**
     * Returns the deepest nesting reachable from one statement node.
     *
     * @param Node $node - Statement node to measure.
     * @param int  $depth - Nesting depth this node sits at.
     * @param bool $hasClosures - Whether the enclosing body may contain a closure.
     *
     * @return int - The maximum nested depth reached from this node.
     */
    private static function walkNode(Node $node, int $depth, bool $hasClosures): int
    {
        // Any statement can hold a closure, such as one in a condition.
        $maximumDepth = $hasClosures ? self::walkClosures($node, $depth) : $depth;

        if (!StmtChildVisitor::isControlFlowStmt($node)) {
            // A non-control-flow statement adds no nesting of its own.
            return $maximumDepth;
        }

        // A switch construct contributes one nesting level even when it has no cases.
        $maximumDepth = max($maximumDepth, $node instanceof Stmt\Switch_ ? $depth + 1 : $depth);

        // Each control block adds a level, except try and finally bodies.
        foreach (StmtChildVisitor::childBlocks($node) as $block) {
            $blockDepth = match ($block->kind) {
                StmtChildBlock::KIND_TRY_BODY, StmtChildBlock::KIND_FINALLY_BODY => $depth,
                default => $depth + 1,
            };
            $maximumDepth = max($maximumDepth, self::walkStatements($block->statements, $blockDepth, $hasClosures));
        }

        return $maximumDepth;
    }

    /**
     * Returns the deepest nesting that closures in a statement reach, outside the blocks of that statement.
     * Conditions, arguments and array items are searched, so a closure measures the same passed to a call or held in a variable.
     *
     * @param Node $statement - Statement of any kind.
     * @param int  $depth     - Nesting depth this statement sits at.
     *
     * @return int - The deepest closure body reached, or the given depth when the statement holds no closure.
     */
    private static function walkClosures(Node $statement, int $depth): int
    {
        $maximumDepth = $depth;
        $pending      = [$statement];

        while (($node = array_pop($pending)) !== null) {
            if ($node instanceof Closure) {
                // A closure body nests one level below the statement that holds it.
                $maximumDepth = max($maximumDepth, self::walkStatements($node->stmts, $depth + 1, true));
                continue;
            }

            // Blocks are measured by the statement they belong to, and an anonymous class's methods as methods of their own.
            foreach (SyntaxTree::childFields($node) as $field) {
                if ($field === 'stmts') {
                    continue;
                }
                $child = $node->{$field};
                if ($child instanceof Node) {
                    $pending[] = $child;
                } elseif (is_array($child)) {
                    // Flags and other plain values sit in lists as well.
                    array_push($pending, ...array_filter($child, static fn (mixed $item): bool => $item instanceof Node));
                }
            }
        }

        return $maximumDepth;
    }

    /**
     * Formats a threshold number for the message, dropping a whole number's ".0" tail.
     *
     * @param int|float $number - Threshold to render; a genuine fraction is kept, a whole value loses its ".0".
     *
     * @return string - The threshold without unnecessary decimal places.
     */
    private static function formatNumber(int|float $number): string
    {

        if (is_float($number) && floor($number) !== $number) {
            return (string) $number;
        }

        return (string) (int) $number;
    }
}

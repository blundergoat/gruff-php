<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Complexity;

use GruffPhp\Rules\Shared\NodeIndex;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;

/**
 * Shared reading of a function or method: the symbol a finding names, whether it has a body to measure,
 * and its full cyclomatic count.
 *
 * Documentation, naming and complexity rules use it to name the callable a finding points at; the
 * cyclomatic rule and the maintainability index read the count.
 */
final class FunctionComplexity
{
    /**
     * Statement node classes that increase cyclomatic complexity by one.
     *
     * @var list<class-string<Node>> - Statement kinds that each add one point to the shared score.
     */
    private const BRANCH_STATEMENT_TYPES = [
        Stmt\If_::class,
        Stmt\ElseIf_::class,
        Stmt\For_::class,
        Stmt\Foreach_::class,
        Stmt\While_::class,
        Stmt\Do_::class,
        Stmt\Catch_::class,
    ];

    /**
     * Expression node classes that increase cyclomatic complexity by one.
     *
     * @var list<class-string<Node>> - Expression kinds that each add one point to the shared score.
     */
    private const BRANCH_EXPRESSION_TYPES = [
        BinaryOp\BooleanAnd::class,
        BinaryOp\BooleanOr::class,
        BinaryOp\LogicalAnd::class,
        BinaryOp\LogicalOr::class,
        BinaryOp\LogicalXor::class,
        Expr\Ternary::class,
        BinaryOp\Coalesce::class,
    ];

    /**
     * Computes the cyclomatic complexity of one function-like node, memoised so a shared node counts once.
     *
     * @param ClassMethod|Function_ $node - Function-like node whose control-flow constructs are counted.
     *
     * @return int - Cyclomatic complexity number.
     */
    public static function computeCyclomaticComplexity(Node $node): int
    {
        static $cyclomaticCache = null;

        if (!$cyclomaticCache instanceof \WeakMap) {
            $cyclomaticCache = new \WeakMap();
        }


        if (isset($cyclomaticCache[$node])) {
            $cached = $cyclomaticCache[$node];
            if (is_int($cached)) {
                // Reuse the memoised score so a node walked by several complexity rules is only counted once.
                return $cached;
            }
        }

        $ccn = 1;


        $counts = NodeIndex::bodyCounts($node);
        foreach ([...self::BRANCH_STATEMENT_TYPES, ...self::BRANCH_EXPRESSION_TYPES] as $class) {
            $ccn += $counts[$class] ?? 0;
        }

        foreach (NodeIndex::descendantsOfAny($node, [Stmt\Case_::class, Expr\Match_::class]) as $child) {
            if ($child instanceof Stmt\Case_) {
                // A null case condition marks the default branch, which adds no decision.
                $ccn += $child->cond === null ? 0 : 1;
                continue;
            }
            foreach ($child->arms as $arm) {
                // The default arm has no conditions, so it adds nothing.
                if ($arm->conds !== null) {
                    $ccn += count($arm->conds);
                }
            }
        }

        $cyclomaticCache[$node] = $ccn;

        return $ccn;
    }

    /**
     * Builds the display symbol for a function-like node (Class::method() or function()).
     *
     * @param ClassMethod|Function_ $node - Function-like node to describe.
     *
     * @return string - Function or method display symbol.
     */
    public static function resolveSymbol(ClassMethod|Function_ $node): string
    {

        if ($node instanceof ClassMethod) {
            $parent    = $node->getAttribute('parent');
            $className = $parent instanceof Stmt\Class_
                || $parent instanceof Stmt\Trait_
                || $parent instanceof Stmt\Enum_
                ? ($parent->name?->toString() ?? 'class@anonymous')
                : null;


            return $className !== null
                ? sprintf('%s::%s()', $className, $node->name->toString())
                : $node->name->toString() . '()';
        }

        return $node->name->toString() . '()';
    }

    /**
     * Reports whether a function or method has a statement body for complexity measurement.
     * A null statement list means a bodyless method; an empty list is still an executable body.
     *
     * @param ClassMethod|Function_ $node - Function-like node under inspection.
     *
     * @return bool - True when the node has a statement body the rule can measure.
     */
    public static function hasExecutableBody(ClassMethod|Function_ $node): bool
    {

        return $node->stmts !== null;
    }
}

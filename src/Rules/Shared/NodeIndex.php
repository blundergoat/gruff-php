<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Shared;

use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Engine\Parser\SyntaxTree;
use PhpParser\Node;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Nop;
use WeakMap;

/**
 * Caches AST node lookups and function-body metrics for rule scans.
 * A unit walk builds preorder buckets for concrete classes and supported ancestors and interfaces.
 * Streaming callers evict the unit's buckets before releasing its AST; body caches use node keys.
 */
final class NodeIndex
{
    /**
     * Caches preorder node buckets under each analysis unit.
     * The universal Node and NodeAbstract types are not indexed.
     *
     * @var WeakMap<AnalysisUnit, UnitNodes>|null - Unit buckets, or null before indexing begins.
     */
    private static ?WeakMap $cache = null;

    /**
     * Caches descendants reached through a function, method, or closure's statements.
     * Entries are keyed by the body-owning node and exclude that node itself.
     *
     * @var WeakMap<Node, list<Node>>|null - Body descendant lists, or null before the first body lookup.
     */
    private static ?WeakMap $bodyCache = null;

    /**
     * Cache keyed on function-like nodes for logical statement line counts.
     *
     * @var WeakMap<Node, int>|null - Cached counts, or null before the first count request.
     */
    private static ?WeakMap $logicalLineCountCache = null;

    /**
     * Caches how often each node class occurs in a body, so a rule can skip bodies without the nodes it looks for.
     *
     * @var WeakMap<Node, array<class-string<Node>, int>>|null - Counts per body, or null before the first request.
     */
    private static ?WeakMap $bodyCountCache = null;

    /**
     * Remove a unit's class-index entry before its AST is released.
     * Node-keyed body and line-count caches are left to WeakMap lifetime handling.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit to remove from the cache.
     *
     * @return void - Removes the unit's class-index entry if it exists.
     */
    public static function evictUnit(AnalysisUnit $analysisUnit): void
    {

        if (self::$cache !== null) {
            unset(self::$cache[$analysisUnit]);
        }
    }

    /**
     * Return cached preorder nodes for a concrete class or indexed ancestor/interface.
     * The universal Node and NodeAbstract types are not indexed.
     *
     * @template T of Node
     * @param AnalysisUnit $analysisUnit - Parsed unit whose AST is indexed.
     * @param class-string<T> $class - Concrete or supported ancestor/interface type whose bucket is requested.
     *
     * @return list<T> - Matching nodes in preorder; empty when the requested type has no indexed bucket.
     */
    public static function nodesOf(AnalysisUnit $analysisUnit, string $class): array
    {
        /** @var list<T> $nodes - The group holds only nodes of the requested class. */
        $nodes = self::index($analysisUnit)->of($class);

        return $nodes;
    }

    /**
     * Returns the union of nodes matching any of several classes, deduplicated, in preorder.
     *
     * @param AnalysisUnit             $analysisUnit - Parsed unit whose AST is indexed.
     * @param list<class-string<Node>> $classes - Node classes to union from the per-unit index.
     *
     * @return list<Node> - union of matching nodes in preorder, deduplicated so a node matching several classes appears once; empty when none match.
     */
    public static function nodesOfAny(AnalysisUnit $analysisUnit, array $classes): array
    {
        $byClass = self::index($analysisUnit);

        if (count($classes) === 1) {
            // Single class needs no dedup, so hand back its cached preorder list directly.
            return $byClass->of($classes[0]);
        }

        $combined = [];
        // Union the buckets for each requested class.
        foreach ($classes as $class) {
            // Key by object id so a node matching two classes is kept only once.
            foreach ($byClass->of($class) as $node) {
                $combined[spl_object_id($node)] = $node;
            }
        }

        return array_values($combined);
    }

    /**
     * Returns every descendant inside a function/method/closure body in preorder, empty for anything else.
     *
     * @param Node $node - Function-like node whose statements should be walked.
     *
     * @return list<Node> - body descendants in preorder; empty when the node has no body or is not function-like.
     */
    public static function bodyDescendants(Node $node): array
    {
        if (!$node instanceof ClassMethod && !$node instanceof Function_ && !$node instanceof Closure) {

            return [];
        }


        return self::bodyIndex($node);
    }

    /**
     * Return each body descendant matching any requested class, once, in preorder.
     *
     * @template T of Node
     * @param Node $node - Function-like node whose body should be scanned.
     * @param list<class-string<T>> $classes - Node classes or interfaces accepted by the filter.
     *
     * @return list<T> - Body descendants matching any supplied class, in preorder, each kept once; empty when no classes or no body.
     */
    public static function descendantsOfAny(Node $node, array $classes): array
    {
        $wanted = [];
        foreach (self::bodyCounts($node) as $present => $count) {
            foreach ($classes as $class) {
                if (is_a($present, $class, true)) {
                    $wanted[$present] = $class;
                    break;
                }
            }
        }
        if ($wanted === []) {
            return [];
        }

        $matches = [];
        foreach (self::bodyDescendants($node) as $descendant) {
            $requested = $wanted[$descendant::class] ?? null;
            if ($requested !== null && $descendant instanceof $requested) {
                $matches[] = $descendant;
            }
        }

        return $matches;
    }

    /**
     * Counts the nodes of a function-like body by their own class.
     *
     * @param Node $node - Function-like node whose body should be counted.
     *
     * @return array<class-string<Node>, int> - Occurrences per node class; empty for anything without a body.
     */
    public static function bodyCounts(Node $node): array
    {
        self::$bodyCountCache ??= new WeakMap();
        $counts = self::$bodyCountCache[$node] ?? null;
        if ($counts === null) {
            $counts = [];
            foreach (self::bodyDescendants($node) as $descendant) {
                $counts[$descendant::class] = ($counts[$descendant::class] ?? 0) + 1;
            }
            self::$bodyCountCache[$node] = $counts;
        }

        return $counts;
    }

    /**
     * Counts the distinct source lines that carry a real statement in a function-like body.
     *
     * @param Node $node - Function-like node whose logical lines should be counted.
     *
     * @return int - Distinct positive statement start lines, excluding Nop nodes; zero when no statements qualify.
     */
    public static function logicalStatementLineCount(Node $node): int
    {
        self::$logicalLineCountCache ??= new WeakMap();
        $cached                      = self::$logicalLineCountCache[$node] ?? null;
        if (is_int($cached)) {

            return $cached;
        }

        $lines = [];

        foreach (self::bodyDescendants($node) as $child) {
            // Skip non-statements and Nop placeholders; they carry no real line.
            if (!$child instanceof Stmt || $child instanceof Nop) {
                continue;
            }

            $line = $child->getStartLine();
            // Exclude unavailable source locations from the logical line count.
            if ($line > 0) {
                $lines[$line] = true;
            }
        }

        $count = count($lines);

        self::$logicalLineCountCache[$node] = $count;

        return $count;
    }

    /**
     * Build or reuse a unit's preorder buckets for supported node hierarchy types.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit whose AST supplies the cached buckets.
     *
     * @return UnitNodes - Preorder buckets; Node and NodeAbstract are excluded.
     */
    private static function index(AnalysisUnit $analysisUnit): UnitNodes
    {
        self::$cache ??= new WeakMap();

        return self::$cache[$analysisUnit] ??= new UnitNodes($analysisUnit->nodes());
    }

    /**
     * Walks a function-like body once and returns its descendants in preorder, memoised against the node.
     *
     * @param ClassMethod|Function_|Closure $node - Callable whose statements are walked once and memoised.
     *
     * @return list<Node> - body descendants in preorder; empty when the body holds no statements.
     */
    private static function bodyIndex(ClassMethod|Function_|Closure $node): array
    {
        self::$bodyCache ??= new WeakMap();

        return self::$bodyCache[$node] ??= SyntaxTree::flatten($node->stmts ?? []);
    }
}

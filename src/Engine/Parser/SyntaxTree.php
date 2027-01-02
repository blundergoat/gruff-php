<?php

declare(strict_types=1);

namespace GruffPhp\Engine\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitor\NameResolver;

/**
 * Walks parsed PHP without php-parser's general traverser, which calls every visitor twice for every node.
 *
 * One walk after parsing resolves names, links parents and lists the nodes. Rules then read that list instead of walking the tree again.
 */
final class SyntaxTree
{
    /**
     * Node classes that never hold another node. More than half of a typical tree is one of these.
     */
    public const LEAVES = [
        Node\Identifier::class => true,
        Node\VarLikeIdentifier::class => true,
        Node\Name::class => true,
        Node\Name\FullyQualified::class => true,
        Node\Name\Relative::class => true,
        Node\Scalar\String_::class => true,
        Node\Scalar\Int_::class => true,
        Node\Scalar\Float_::class => true,
        Node\InterpolatedStringPart::class => true,
        Stmt\Nop::class => true,
        Stmt\InlineHTML::class => true,
    ];

    /**
     * Child fields that hold a flag and never a node, whatever the node class.
     */
    private const FLAG_FIELDS = ['flags', 'byRef', 'static', 'unpack', 'variadic'];

    /**
     * Common node classes the name resolver ignores. A class missing here only costs a call that does nothing.
     */
    private const WITHOUT_NAMES_TO_RESOLVE = [
        Expr\Variable::class => true,
        Expr\MethodCall::class => true,
        Expr\PropertyFetch::class => true,
        Expr\Assign::class => true,
        Expr\Array_::class => true,
        Expr\ArrayDimFetch::class => true,
        Expr\BinaryOp\Concat::class => true,
        Expr\BinaryOp\Identical::class => true,
        Expr\BinaryOp\NotIdentical::class => true,
        Expr\BinaryOp\BooleanAnd::class => true,
        Expr\BinaryOp\BooleanOr::class => true,
        Expr\BooleanNot::class => true,
        Node\Arg::class => true,
        Node\ArrayItem::class => true,
        Node\Param::class => true,
        Node\PropertyItem::class => true,
        Node\UseItem::class => true,
        Stmt\Expression::class => true,
        Stmt\Return_::class => true,
        Stmt\If_::class => true,
    ];

    /**
     * Child fields worth reading, per node class.
     *
     * @var array<class-string<Node>, list<string>>
     */
    private static array $childFields = [];

    /**
     * Resolves names and links each node to its parent, the way php-parser's NameResolver and ParentConnectingVisitor do together.
     *
     * @param list<Node>   $statements   - Freshly parsed file.
     * @param NameResolver $nameResolver - Resolver that has not seen this file.
     *
     * @return list<Node> - Every node of the file, each before its children.
     */
    public static function connect(array $statements, NameResolver $nameResolver): array
    {
        $nameResolver->beforeTraverse($statements);
        $nodes = [];
        foreach ($statements as $statement) {
            self::connectNode($statement, $nameResolver, $nodes);
        }

        return $nodes;
    }

    /**
     * Lists the given nodes and everything below them, each node before its children.
     *
     * @param array<array-key, mixed> $roots - Nodes to start from; other values are skipped.
     *
     * @return list<Node> - Preorder list including the roots.
     */
    public static function flatten(array $roots): array
    {
        $nodes = [];
        foreach ($roots as $root) {
            if ($root instanceof Node) {
                self::collect($root, $nodes);
            }
        }

        return $nodes;
    }

    /**
     * Lists the fields of a node that can hold other nodes.
     *
     * @param Node $node - Node whose class decides the fields.
     *
     * @return list<string> - Field names in source order; empty for a leaf.
     */
    public static function childFields(Node $node): array
    {
        return self::$childFields[$node::class] ??= isset(self::LEAVES[$node::class])
            ? []
            : array_values(array_diff($node->getSubNodeNames(), self::FLAG_FIELDS));
    }

    /**
     * Visits one node and its children.
     *
     * @param Node         $node         - Node being visited; its own parent link is already set.
     * @param NameResolver $nameResolver - Resolver for this file.
     * @param list<Node>   $nodes        - Preorder list, extended in place.
     *
     * @return void
     */
    private static function connectNode(Node $node, NameResolver $nameResolver, array &$nodes): void
    {
        $nodes[] = $node;
        $class   = $node::class;
        if (!isset(self::WITHOUT_NAMES_TO_RESOLVE[$class])) {
            // The resolver may replace names below this node, so it runs before the children are read.
            $nameResolver->enterNode($node);
        }

        foreach (self::$childFields[$class] ?? self::childFields($node) as $field) {
            $children = $node->{$field};
            if ($children instanceof Node) {
                $children->setAttribute('parent', $node);
                if (isset(self::LEAVES[$children::class])) {
                    $nodes[] = $children;
                } else {
                    self::connectNode($children, $nameResolver, $nodes);
                }
            } elseif (is_array($children)) {
                foreach ($children as $child) {
                    if ($child instanceof Node) {
                        $child->setAttribute('parent', $node);
                        self::connectNode($child, $nameResolver, $nodes);
                    }
                }
            }
        }
    }

    /**
     * Appends a node and everything below it.
     *
     * @param Node       $node  - Node to append.
     * @param list<Node> $nodes - Preorder list, extended in place.
     *
     * @return void
     */
    private static function collect(Node $node, array &$nodes): void
    {
        $nodes[] = $node;
        foreach (self::$childFields[$node::class] ?? self::childFields($node) as $field) {
            $children = $node->{$field};
            if ($children instanceof Node) {
                if (isset(self::LEAVES[$children::class])) {
                    $nodes[] = $children;
                } else {
                    self::collect($children, $nodes);
                }
            } elseif (is_array($children)) {
                foreach ($children as $child) {
                    if ($child instanceof Node) {
                        self::collect($child, $nodes);
                    }
                }
            }
        }
    }
}

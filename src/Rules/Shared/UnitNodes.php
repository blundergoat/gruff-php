<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Shared;

use PhpParser\Node;
use PhpParser\NodeAbstract;

/**
 * Nodes of one parsed file, grouped by class. Groups for a base class or interface are built when a rule first asks for them.
 */
final class UnitNodes
{
    /**
     * Whether a concrete node class belongs to a requested class, remembered for the whole process.
     *
     * @var array<string, array<class-string<Node>, bool>>
     */
    private static array $belongs = [];

    /**
     * Nodes by their own class, keyed by position in the file's preorder list.
     *
     * @var array<class-string<Node>, array<int, Node>>
     */
    private array $byOwnClass = [];

    /**
     * Groups already handed to a rule.
     *
     * @var array<string, list<Node>>
     */
    private array $byRequest = [];

    /**
     * Groups the nodes of one file.
     *
     * @param list<Node> $nodes - Every node of the file in preorder.
     */
    public function __construct(public readonly array $nodes)
    {
        foreach ($nodes as $position => $node) {
            $this->byOwnClass[$node::class][$position] = $node;
        }
    }

    /**
     * Lists the nodes that belong to a class or interface.
     *
     * @param class-string<Node> $class - Requested class. The two types every node shares have no group.
     *
     * @return list<Node> - Matching nodes in preorder.
     */
    public function of(string $class): array
    {
        return $this->byRequest[$class] ??= $this->collect($class);
    }

    /**
     * Joins the groups of every class that belongs to the requested one.
     *
     * @param class-string<Node> $class - Requested class or interface.
     *
     * @return list<Node> - Matching nodes in preorder.
     */
    private function collect(string $class): array
    {
        if ($class === Node::class || $class === NodeAbstract::class) {
            return [];
        }

        $matches = [];
        $groups  = 0;
        foreach ($this->byOwnClass as $ownClass => $nodes) {
            if (self::$belongs[$class][$ownClass] ??= is_a($ownClass, $class, true)) {
                $matches += $nodes;
                $groups++;
            }
        }
        if ($groups > 1) {
            ksort($matches);
        }

        return array_values($matches);
    }
}

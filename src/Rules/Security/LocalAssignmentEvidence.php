<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Security;

use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Rules\Shared\NodeIndex;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;

/**
 * Proves that a local variable reaching a sink can only hold values its own function assigned in plain sight.
 *
 * Sink rules suppress findings for accepted forms, such as `$id = (int) $_POST['id']` reaching header().
 * The initial value comes from an accepted assignment or, if the rule opts in, an int parameter.
 * Every later write in the function or its closures must be a plain assignment the rule accepts.
 *
 * Any write the scan cannot follow refuses the proof, so the finding stays:
 * - a compound, by-reference, loop or destructuring write;
 * - another parameter, global, static, catch or closure-use binding;
 * - a variable-variable, extract(), parse_str(), eval() or an include.
 */
final class LocalAssignmentEvidence
{
    /**
     * Superglobals a local name must not shadow, beyond the request-input set.
     *
     * @var list<string> - Additional names excluded from local-variable proofs.
     */
    private const OTHER_SUPERGLOBALS = ['GLOBALS', '_ENV', '_SESSION'];

    /**
     * Calls that can create or overwrite any local by name, such as `extract($_POST)`.
     *
     * @var list<string> - Global function names that invalidate local-assignment proofs.
     */
    private const BY_NAME_WRITERS = ['extract', 'parse_str', 'mb_parse_str'];

    /**
     * Reports whether a sink operand is a local that only ever holds values the calling rule accepts.
     *
     * @param AnalysisUnit         $analysisUnit - Parsed file searched for the local's writes.
     * @param Node                 $sinkOperand - Part of the sink's value, such as `$id` in `header('X-Id: ' . $id)`.
     * @param callable(Expr): bool $acceptsValue - Whether one assigned value is safe for this sink.
     * @param bool                 $mayPassToCalls - Whether the local may be passed to calls; a by-reference callee could write it unseen.
     * @param bool                 $acceptsIntegerParameter - Whether an int parameter can provide the initial value.
     * @return bool - True when an accepted source precedes the sink and all writes remain accepted.
     */
    public static function onlyEverHolds(
        AnalysisUnit $analysisUnit,
        Node $sinkOperand,
        callable $acceptsValue,
        bool $mayPassToCalls,
        bool $acceptsIntegerParameter = false,
    ): bool {
        $owningFunction = SecurityNodeHelper::enclosingFunctionLike($sinkOperand);
        // File-scope code can be reached from anywhere, and extract() or an include can set any local, so neither proves anything.
        if (!$sinkOperand instanceof Expr\Variable || !self::isPlainLocal($sinkOperand)
            || !$owningFunction instanceof FunctionLike || self::hasByNameWriter($analysisUnit, $owningFunction)) {
            return false;
        }

        $hasInitialValue = false;
        // Every occurrence of the name in the function decides, including ones after the sink that a loop could run first.
        foreach (NodeIndex::nodesOf($analysisUnit, Expr\Variable::class) as $occurrence) {
            // A variable in another function is a different local.
            if (!self::isWithin($occurrence, $owningFunction)) {
                continue;
            }

            // A variable-variable such as `$$name = $_GET['x']` could write this local too.
            if (!is_string($occurrence->name)) {
                return false;
            }


            if ($occurrence->name !== $sinkOperand->name) {
                continue;
            }

            $parent = $occurrence->getAttribute('parent');
            // A non-reference, non-variadic int parameter starts with a PHP-checked value at the function boundary.
            if ($acceptsIntegerParameter && $parent instanceof Node\Param && self::isIntegerParameter($parent, $owningFunction)) {
                $hasInitialValue = true;
                continue;
            }

            // A plain assignment is the only write the rule can judge, by its assigned value.
            if ($parent instanceof Expr\Assign && $parent->var === $occurrence) {
                // One unaccepted value, in any branch or loop pass, keeps the finding.
                if (!$acceptsValue($parent->expr)) {
                    return false;
                }

                $hasInitialValue = $hasInitialValue
                    || (SecurityNodeHelper::enclosingFunctionLike($parent) === $owningFunction && $parent->getEndFilePos() < $sinkOperand->getStartFilePos());
                continue;
            }

            // Any other write, or a call that may take the local by reference, could put a value the rule never saw.
            if (self::isHiddenWrite($occurrence, $parent) || (!$mayPassToCalls && $parent instanceof Node\Arg)) {
                return false;
            }
        }

        return $hasInitialValue;
    }

    /**
     * Checks a fixed version query or executable lookup against the literal names in its enclosing loop.
     *
     * @param AnalysisUnit $analysisUnit - File containing the executable list and its uses.
     * @param Expr         $command      - Complete command passed to the shell.
     * @param string       $functionName - PHP shell function receiving the command.
     * @return bool - True when the exact probe uses a program from an unchanged literal list.
     */
    public static function isLiteralExecutableProbe(AnalysisUnit $analysisUnit, Expr $command, string $functionName): bool
    {
        if (!in_array($functionName, ['exec', 'shell_exec'], true)) {
            return false;
        }

        $parts    = SecurityNodeHelper::flattenedOperands($command);
        $literals = array_map(static fn(Node $part): ?string => $part instanceof Node\Scalar\String_ || $part instanceof Node\InterpolatedStringPart
            ? $part->value
            : null, $parts);
        $program = match ([$functionName, $literals]) {
            ['exec', [null, ' -v']], ['exec', [null, ' --version']] => $parts[0],
            ['shell_exec', ['command -v ', null, '; echo $?']]     => $parts[1],
            default                                               => null,
        };
        if (!$program instanceof Expr\Variable) {
            return false;
        }

        $executablePattern = $functionName === 'exec'
            ? '~\A(?:[a-zA-Z0-9_./-]+|[a-zA-Z]:[\\\\](?:[a-zA-Z0-9_.-]+[\\\\])*[a-zA-Z0-9_.-]+)\z~'
            : '~\A[A-Za-z0-9_][A-Za-z0-9_.-]*\z~';

        return self::readsLiteralLoopItem(
            $analysisUnit,
            $program,
            static fn(Expr $name): bool =>
                // Match executable words without whitespace or shell metacharacters.
                $name instanceof Node\Scalar\String_ && preg_match($executablePattern, $name->value) === 1,
            allowValueReturn: true,
        );
    }

    /**
     * Proves a value comes from a by-value loop over an unchanged literal list.
     * @param AnalysisUnit         $analysisUnit     - File supplying variable occurrences and scope operations.
     * @param Expr\Variable        $elementRead      - Read of the element inside the loop body.
     * @param callable(Expr): bool $acceptsItem      - Rule-specific check for each literal list item.
     * @param bool                 $allowValueReturn - Whether the function may also return the selected item by value.
     * @return bool - True when every element and every use meets the proof.
     */
    public static function readsLiteralLoopItem(
        AnalysisUnit $analysisUnit,
        Expr\Variable $elementRead,
        callable $acceptsItem,
        bool $allowValueReturn = false,
    ): bool {
        $scope = SecurityNodeHelper::enclosingFunctionLike($elementRead);
        if (!self::isPlainLocal($elementRead) || !$scope instanceof FunctionLike || self::hasByNameWriter($analysisUnit, $scope)) {
            return false;
        }

        $loop = self::loopBindingRead($elementRead);
        if ($loop === null || $loop->byRef || !$loop->expr instanceof Expr\Variable || !self::isPlainLocal($loop->expr)) {
            return false;
        }

        $list = self::unchangedLoopList($analysisUnit, $scope, $loop, $loop->expr, $elementRead, $allowValueReturn);
        if ($list === null || $list->items === []) {
            return false;
        }
        foreach ($list->items as $item) {
            if ($item->key !== null || $item->byRef || $item->unpack || !$acceptsItem($item->value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Checks the loop's list and element names for any additional use.
     * @param AnalysisUnit  $analysisUnit     - File containing the loop.
     * @param FunctionLike  $scope            - Function owning both locals.
     * @param Stmt\Foreach_ $loop             - By-value iteration.
     * @param Expr\Variable $listRead         - List operand of the loop.
     * @param Expr\Variable $elementRead      - Element read in the sink.
     * @param bool          $allowValueReturn - Whether a direct return by value can read the element.
     * @return Expr\Array_|null - Literal initializer, or null when another use can affect either local.
     */
    private static function unchangedLoopList(
        AnalysisUnit $analysisUnit,
        FunctionLike $scope,
        Stmt\Foreach_ $loop,
        Expr\Variable $listRead,
        Expr\Variable $elementRead,
        bool $allowValueReturn,
    ): ?Expr\Array_ {
        $list = null;
        foreach (NodeIndex::nodesOf($analysisUnit, Expr\Variable::class) as $use) {
            if (!self::isWithin($use, $scope)) {
                continue;
            }
            if ($allowValueReturn && $use->name === $elementRead->name && $use->getAttribute('parent') instanceof Stmt\Return_
                && !$scope->returnsByRef() && SecurityNodeHelper::enclosingFunctionLike($use) === $scope) {
                continue;
            }
            if (!is_string($use->name) || ($use->name === $elementRead->name && $use !== $elementRead && $use !== $loop->valueVar)) {
                return null;
            }

            // An assigned list can only be written once and read by the iterator, so offsets and aliases cannot change it.
            if ($use->name === $listRead->name && $use !== $listRead) {
                $list = $list === null ? self::listAssignedBeforeLoop($use, $loop) : null;
                if ($list === null) {
                    return null;
                }
            }
        }

        return $list;
    }

    /**
     * Finds the loop binding that supplies the read inside its statement list.
     * @param Expr\Variable $elementRead - Element used in the sink.
     * @return Stmt\Foreach_|null - Loop in the read's own function, or null for another branch or scope.
     */
    private static function loopBindingRead(Expr\Variable $elementRead): ?Stmt\Foreach_
    {
        $child = $elementRead;
        $parent = $child->getAttribute('parent');
        while ($parent instanceof Node && !$parent instanceof FunctionLike) {
            if ($parent instanceof Stmt\Foreach_ && $parent->valueVar instanceof Expr\Variable
                && $parent->valueVar->name === $elementRead->name) {
                return in_array($child, $parent->stmts, true) ? $parent : null;
            }
            $child = $parent;
            $parent = $child->getAttribute('parent');
        }

        return null;
    }

    /**
     * Accepts a statement assigning a literal list before the loop in the same statement list.
     * @param Expr\Variable $use - Assignment target of the iterated local.
     * @param Stmt\Foreach_ $loop - Iteration that can use the assignment.
     * @return Expr\Array_|null - Assigned list when its statement precedes the loop directly in that body.
     */
    private static function listAssignedBeforeLoop(Expr\Variable $use, Stmt\Foreach_ $loop): ?Expr\Array_
    {
        $assignment = $use->getAttribute('parent');
        if (!$assignment instanceof Expr\Assign || $assignment->var !== $use || !$assignment->expr instanceof Expr\Array_) {
            return null;
        }

        $statement = $assignment->getAttribute('parent');

        return $statement instanceof Stmt\Expression && $statement->getAttribute('parent') === $loop->getAttribute('parent')
            && $statement->getEndFilePos() >= 0 && $statement->getEndFilePos() < $loop->getStartFilePos()
            ? $assignment->expr : null;
    }

    /**
     * Checks whether a sink reads a statically named local the runtime cannot populate.
     * @param Expr\Variable $operand - Variable read at the sink.
     * @return bool - True for a plain local variable that can be tracked by name.
     */
    private static function isPlainLocal(Expr\Variable $operand): bool
    {
        // An HTTP stream read can populate this local without a source assignment.
        return is_string($operand->name) && !in_array($operand->name, ['this', 'http_response_header'], true)
            && !in_array($operand->name, [...SecurityNodeHelper::userInputSuperglobals(), ...self::OTHER_SUPERGLOBALS], true);
    }

    /**
     * Checks for a parameter whose own function receives it as an integer value.
     * @param Node\Param   $parameter      - Parameter binding considered as a source of a spliced local.
     * @param FunctionLike $owningFunction - Function containing the sink operand.
     * @return bool - True for a plain int parameter of the same function.
     */
    private static function isIntegerParameter(Node\Param $parameter, FunctionLike $owningFunction): bool
    {
        return !$parameter->byRef && !$parameter->variadic && $parameter->type instanceof Node\Identifier
            && $parameter->type->toLowerString() === 'int' && SecurityNodeHelper::enclosingFunctionLike($parameter) === $owningFunction;
    }

    /**
     * Reports whether a function subtree contains syntax treated as capable of writing locals by name.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file to search.
     * @param FunctionLike $owningFunction - Function whose body is checked, closures inside it included.
     *
     * @return bool - True when a listed by-name call, eval expression, or include expression appears in the scanned function subtree.
     */
    private static function hasByNameWriter(AnalysisUnit $analysisUnit, FunctionLike $owningFunction): bool
    {
        // eval() and include hide writes from this scan; the listed calls are conservatively treated as by-name writers.
        foreach (NodeIndex::nodesOfAny($analysisUnit, [Expr\FuncCall::class, Expr\Eval_::class, Expr\Include_::class]) as $candidate) {
            if (self::writesLocalsByName($candidate) && self::isWithin($candidate, $owningFunction)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recognises potential by-name writes, including imported aliases for global writer functions.
     * @param Node $candidate - Call, eval or include node selected by the index.
     * @return bool - True when the operation can replace a variable in the current scope.
     */
    private static function writesLocalsByName(Node $candidate): bool
    {
        if (!$candidate instanceof Expr\FuncCall) {
            return true;
        }

        $resolved = $candidate->name instanceof Node\Name ? $candidate->name->getAttribute('resolvedName') : null;

        return in_array(SecurityNodeHelper::globalFunctionName($candidate), self::BY_NAME_WRITERS, true)
            || ($resolved instanceof Node\Name && in_array($resolved->toLowerString(), self::BY_NAME_WRITERS, true));
    }

    /**
     * Reports whether a local occurrence invalidates the scan's plain-assignment evidence.
     *
     * @param Expr\Variable $occurrence - Occurrence of the local.
     * @param mixed         $parent - Parent node used to distinguish assignments, bindings, and ordinary reads.
     *
     * @return bool - True for non-plain assignments and bindings that invalidate the caller's local-value evidence.
     */
    private static function isHiddenWrite(Expr\Variable $occurrence, mixed $parent): bool
    {
        // The whole-value proof does not follow offset uses, which can mutate or alias a string or array.
        if ($parent instanceof Expr\ArrayDimFetch && $parent->var === $occurrence) {
            return true;
        }

        // $alias = &$id lets a later $alias = $_GET['x'] change the local, whichever side it is on.
        if ($parent instanceof Expr\AssignRef) {
            return true;
        }

        // Compound assignments change the local outside the plain-assignment sequence this scan accepts.
        if ($parent instanceof Expr\AssignOp) {
            return $parent->var === $occurrence;
        }

        if ($parent instanceof Expr\PreInc || $parent instanceof Expr\PreDec || $parent instanceof Expr\PostInc || $parent instanceof Expr\PostDec) {
            return true;
        }

        // foreach ($_GET['ids'] as $id) binds the local to each element.
        if ($parent instanceof Stmt\Foreach_) {
            return $parent->keyVar === $occurrence || $parent->valueVar === $occurrence;
        }

        // [&$id] aliases the local, and [$id] = $_GET['pair'] binds it to an element.
        if ($parent instanceof Node\ArrayItem) {
            return $parent->byRef || self::isDestructuringTarget($parent);
        }

        // These bindings are initialized or captured outside the plain-assignment path accepted by this evidence check.
        return $parent instanceof Stmt\Global_ || $parent instanceof Node\StaticVar || $parent instanceof Stmt\Catch_
            || $parent instanceof Node\ClosureUse || $parent instanceof Node\Param;
    }

    /**
     * Reports whether an array item sits in a list that is being assigned to, rather than an array being read.
     *
     * @param Node\ArrayItem $arrayItem - Array entry holding the local.
     *
     * @return bool - True for `[$id] = ...` or `foreach (... as [$id])`; false for `['id' => $id]` built from the local.
     */
    private static function isDestructuringTarget(Node\ArrayItem $arrayItem): bool
    {
        $container = $arrayItem->getAttribute('parent');
        // Nested destructuring such as `[[$id]] = ...` climbs through the inner lists to the outermost one.
        while ($container instanceof Expr\Array_ || $container instanceof Expr\List_ || $container instanceof Node\ArrayItem) {
            $parent = $container->getAttribute('parent');

            if (($parent instanceof Expr\Assign || $parent instanceof Expr\AssignRef) && $parent->var === $container) {
                return true;
            }


            if ($parent instanceof Stmt\Foreach_ && ($parent->valueVar === $container || $parent->keyVar === $container)) {
                return true;
            }

            $container = $parent;
        }

        return false;
    }

    /**
     * Reports whether a node sits inside a function, closures nested in it included.
     *
     * @param Node         $node - Node to place.
     * @param FunctionLike $owningFunction - Function to look for among the node's ancestors.
     *
     * @return bool - True when the given function is an ancestor; false for nodes outside its subtree.
     */
    private static function isWithin(Node $node, FunctionLike $owningFunction): bool
    {
        $ancestor = $node->getAttribute('parent');

        while ($ancestor instanceof Node) {

            if ($ancestor === $owningFunction) {
                return true;
            }

            $ancestor = $ancestor->getAttribute('parent');
        }

        return false;
    }
}

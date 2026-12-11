<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Security;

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
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Detects unescaped request data reaching `echo`, `print`, `printf`, and `vprintf`, tracing same-scope local assignments.
 *
 * Accepts recognized escapers, encoders, numeric casts, probes, and formatters; JSON encoding requires sibling headers to stay JSON.
 * Excludes output after a recognized top-level CLI guard when no executable code precedes the guard.
 */
final class ReflectedXssRule implements RuleInterface
{
    /** Stable rule identifier for reflected-XSS findings. */
    public const ID = 'security.reflected-xss';

    /**
     * Functions treated as safe wrappers when tracing request data toward HTML output.
     *
     * `esc_url_raw` is deliberately absent: it prepares a URL for storage and does not encode it for HTML.
     *
     * @var list<string> - Global function names accepted as safe wrappers.
     */
    private const ESCAPER_FUNCTIONS = [
        'htmlspecialchars',
        'htmlentities',
        'e',
        'esc_html',
        'esc_attr',
        'esc_url',
        'urlencode',
        'rawurlencode',
        'intval',
        'floatval',
        'boolval',
    ];

    /**
     * Output functions that print their arguments into the response body.
     *
     * @var list<string> - Global function names inspected as formatted-output sinks.
     */
    private const PRINTF_SINKS = ['printf', 'vprintf'];

    /**
     * Number formatters whose numeric input is treated as safe for HTML output.
     *
     * @var list<string> - Function names whose first positional argument is accepted as numeric input.
     */
    private const NUMERIC_FORMATTERS = ['absint', 'number_format', 'number_format_i18n'];

    /**
     * Built-ins that return integers or false, so the result cannot carry request text into HTML output.
     *
     * @var list<string> - Lowercase global function names; a same-named namespaced function does not match.
     */
    private const SCALAR_RESULT_FUNCTIONS = ['count', 'sizeof', 'strlen', 'substr_count', 'strtotime'];


    /**
     * Describes the rule for `list-rules` and for each finding it reports.
     *
     * @return RuleDefinition - warning-severity, medium-confidence security metadata plus the escaping false-positive shape
     */
    public function definition(): RuleDefinition
    {
        // Warning-level because unescaped request output can run an attacker's script in a visitor's browser.
        return new RuleDefinition(
            id:                  self::ID,
            name:                'Reflected XSS sink',
            pillar:              Pillar::Security,
            tier:                RuleTier::V01,
            defaultSeverity:     Severity::Warning,
            confidence:          Confidence::Medium,
            description:         'Request-derived data echoed/printed without HTML escaping (reflected XSS).',
            falsePositiveShapes: [
                                     [
                                         'shape'      => 'Request value escaped or cast before output (htmlspecialchars, e(), WordPress esc_html/esc_attr/esc_url, or (int)).',
                                         'mitigation' => 'The rule treats escaper/encoder/numeric-cast wrappers as safe; wrap the value at the output site.',
                                     ],
                                 ],
        );
    }


    /**
     * Checks echo, print, printf and vprintf for unescaped request input.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file the user asked to analyse.
     * @param RuleContext  $ruleContext - Unused; the rule interface requires it, and this rule reads no options or project root.
     *
     * @return list<Finding> - One finding per matched output node; empty when no unescaped request source is detected.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $findings            = [];
        $commandLineGuard    = $this->commandLineGuard($analysisUnit);
        $allowServerSoftware = $this->hasReadOnlyServerSoftware($analysisUnit);


        // Inspect every echo statement in the file for unescaped request data.
        foreach (NodeIndex::nodesOf($analysisUnit, Stmt\Echo_::class) as $echo) {
            // Output classified as command-line-only is outside this page-oriented XSS rule.
            if ($this->runsOnlyFromCommandLine($echo, $commandLineGuard)) {
                continue;
            }

            $isJsonResponse = $this->answersWithJson($echo, $analysisUnit);

            // Check each comma-separated expression passed to echo.
            foreach ($echo->exprs as $echoedValue) {
                // One raw request value is enough to report the echo once.
                if ($this->printsRawRequestData($echoedValue, $analysisUnit, $isJsonResponse, $allowServerSoftware)) {
                    $findings[] = $this->xssFinding($analysisUnit, $echo->getStartLine(), 'echo');
                    break;
                }
            }
        }

        // Inspect every print expression in the file for unescaped request data.
        foreach (NodeIndex::nodesOf($analysisUnit, Expr\Print_::class) as $print) {
            $isJsonResponse = $this->answersWithJson($this->statementHolding($print), $analysisUnit);

            // Flag print when it is reachable from web requests and outputs raw request data.
            if (!$this->runsOnlyFromCommandLine($print, $commandLineGuard)
                && $this->printsRawRequestData($print->expr, $analysisUnit, $isJsonResponse, $allowServerSoftware)) {
                $findings[] = $this->xssFinding($analysisUnit, $print->getStartLine(), 'print');
            }
        }

        // Inspect global printf() and vprintf() calls that write formatted output directly to the response body.
        foreach (NodeIndex::nodesOf($analysisUnit, Expr\FuncCall::class) as $call) {
            $functionName = SecurityNodeHelper::globalFunctionName($call);

            // Skip unrelated calls and CLI-only output that cannot execute in a browser response.
            if ($functionName === null || !in_array($functionName, self::PRINTF_SINKS, true) || $this->runsOnlyFromCommandLine($call, $commandLineGuard)) {
                continue;
            }

            $isJsonResponse = $this->answersWithJson($this->statementHolding($call), $analysisUnit);

            // Check every argument because either the format string or a substituted value may carry raw request data.
            foreach ($call->args as $argument) {
                // One raw request argument is enough to report the call once.
                if ($argument instanceof Node\Arg
                    && $this->printsRawRequestData($argument->value, $analysisUnit, $isJsonResponse, $allowServerSoftware)) {
                    $findings[] = $this->xssFinding($analysisUnit, $call->getStartLine(), $functionName);
                    break;
                }
            }
        }

        return $findings;
    }

    /**
     * Reports whether a printed value carries raw request data, directly or through a local variable.
     *
     * @param Expr         $printedValue   - Value being echoed or printed.
     * @param AnalysisUnit $analysisUnit   - Parsed file whose top-level statements supply assignments for output outside a function.
     * @param bool         $isJsonResponse - Whether the response is JSON, so json_encode() output counts as safe.
     *
     * @param bool         $allowServerSoftware - Whether the file only reads server metadata.
     * @return bool - True when a direct source or tracked local lacks a recognized safe wrapper; false when none is found.
     */
    private function printsRawRequestData(
        Expr $printedValue,
        AnalysisUnit $analysisUnit,
        bool $isJsonResponse,
        bool $allowServerSoftware,
    ): bool
    {
        // First check direct request superglobals such as $_GET['name'] inside the printed expression.
        foreach ($this->requestInputLeaves($printedValue, $allowServerSoftware) as $requestInput) {
            // Flag immediately when any direct superglobal reaches the sink without escaping or casting.
            if (!$this->isMadeSafeBefore($requestInput, $printedValue, $isJsonResponse)) {
                return true;
            }
        }

        $owningFunction = $this->enclosingFunctionLike($printedValue);
        $statements     = $owningFunction instanceof FunctionLike ? ($owningFunction->getStmts() ?? []) : $analysisUnit->statements;
        $hasInlineAssignment = (new NodeFinder())->findFirst($printedValue, SecurityNodeHelper::isTaintTrackedAssignment(...)) !== null;
        $taintedLocals = $hasInlineAssignment ? [] : $this->localsHoldingRawRequestData(
            array_values($statements), $owningFunction, $printedValue, $isJsonResponse, $printedValue->getStartFilePos(), $allowServerSoftware,
        );
        foreach ($this->variableLeaves($printedValue) as $variable) {
            $parent = $variable->getAttribute('parent');
            // An assignment target or safely encoded expression does not expose the raw request value through this output.
            if (!is_string($variable->name) || ($parent instanceof Expr\Assign && $parent->var === $variable)
                || $this->isMadeSafeBefore($variable, $printedValue, $isJsonResponse)) {
                continue;
            }
            // An assignment inside the output expression can change which variables still contain request data at each read.
            if ($hasInlineAssignment) {
                $taintedLocals = $this->localsHoldingRawRequestData(
                    array_values($statements), $owningFunction, $printedValue, $isJsonResponse, $variable->getStartFilePos(), $allowServerSoftware,
                );
            }
            // Report a local variable only when it can still hold unescaped request data at the output site.
            if (isset($taintedLocals[$variable->name])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Replays a function's assignments up to the output and returns the locals that still hold raw request data there.
     *
     * @param list<Stmt>        $statements - Statements of the function, or of the file for top-level output.
     * @param FunctionLike|null $owningFunction - Function that holds the output; null for top-level code.
     * @param Expr              $printedValue - Output expression that bounds the replay.
     * @param bool              $isJsonResponse - Whether the response is JSON, so json_encode() output counts as safe.
     *
     * @param int $outputPosition - Byte position at which the output reads the variable.
     * @param bool $allowServerSoftware - Whether the file only reads server metadata.
     * @return array<string, Expr> - Last raw writes that can reach the output.
     */
    private function localsHoldingRawRequestData(
        array $statements,
        ?FunctionLike $owningFunction,
        Expr $printedValue,
        bool $isJsonResponse,
        int $outputPosition,
        bool $allowServerSoftware,
    ): array
    {
        // Without a source position the order of assignments is unknown, so no local is trusted as tainted.
        if ($outputPosition < 0) {
            return [];
        }

        $taintedLocals = [];
        $alternateRawWrites = [];
        $taintWithoutScalarResults = [];
        $nodeFinder = new NodeFinder();
        $sinkAncestorIds = SecurityNodeHelper::ancestorIdsWithin($printedValue, $owningFunction);
        $hasGoto = null;

        // Replay writes in evaluation order within the scope of the output.
        foreach ($this->precedingAssignments($statements, $owningFunction, $outputPosition) as $assignment) {
            $localName = SecurityNodeHelper::assignmentTargetName($assignment);
            // A property or array element target, such as `$this->name = ...`, is outside local tracking.
            if ($localName === null) {
                continue;
            }

            // Raw request data on the right-hand side, such as `$name = $_GET['name']`, taints the local.
            if ($this->carriesRawRequestData($assignment->expr, $taintedLocals, $isJsonResponse, $allowServerSoftware)) {
                $taintedLocals[$localName] = $assignment;
                unset($alternateRawWrites[$localName]);
                $taintWithoutScalarResults[$localName] = true;
                continue;
            }

            if ($this->copiesAlternateRawValue($assignment->expr, $alternateRawWrites)) {
                $alternateRawWrites[$localName] = $assignment;
                if ($assignment instanceof Expr\Assign) {
                    unset($taintedLocals[$localName]);
                }
                $taintWithoutScalarResults[$localName] = true;
                continue;
            }

            // $taintWithoutScalarResults also keeps locals built from request data by a comparison, count or literal ternary.
            // Copying such a local, as in `$name = $length`, faces the same overwrite check below as the scalar write itself.
            // A plain `=` of unrelated data drops the local from that set.
            $dependsOnScalarResult = $this->carriesRawRequestData(
                $assignment->expr, $taintWithoutScalarResults, $isJsonResponse, $allowServerSoftware, false,
            );
            if ($dependsOnScalarResult) {
                $taintWithoutScalarResults[$localName] = true;
            } elseif ($assignment instanceof Expr\Assign) {
                unset($taintWithoutScalarResults[$localName]);
            }

            // Appending clean text with `.=` keeps whatever the local already held.
            if ($assignment instanceof Expr\AssignOp\Concat) {
                continue;
            }

            // A scalar-result write clears raw data only as a plain statement beside the output in a function with no goto.
            // A write inside a branch or loop may not have run, so the earlier raw value can still reach the output.
            if ($dependsOnScalarResult && isset($taintedLocals[$localName])
                && (!$this->isDirectOverwriteBefore($assignment, $printedValue)
                    || ($hasGoto ??= $nodeFinder->findFirstInstanceOf($statements, Stmt\Goto_::class) !== null))
            ) {
                continue;
            }

            // Preserve the raw write for this output without inferring what later calls return from it.
            $alternateRawWrites[$localName] = $this->rawWriteFromAlternateBranch(
                $assignment,
                $taintedLocals[$localName] ?? $alternateRawWrites[$localName] ?? null,
                $sinkAncestorIds,
            );
            unset($taintedLocals[$localName]);
        }

        return $taintedLocals + array_filter($alternateRawWrites);
    }

    /**
     * Follows conditional taint through plain string assembly without guessing what an arbitrary call returns.
     * @param Expr $assignedValue - Value about to be assigned to a local.
     * @param array<string, Expr|null> $rawWrites - Writes that can reach the sink from alternate branches.
     * @return bool - True when the value copies or concatenates at least one such local.
     */
    private function copiesAlternateRawValue(Expr $assignedValue, array $rawWrites): bool
    {
        if ($assignedValue instanceof Expr\Variable) {
            return is_string($assignedValue->name) && isset($rawWrites[$assignedValue->name]);
        }

        if ($assignedValue instanceof Expr\BinaryOp\Concat) {
            return $this->copiesAlternateRawValue($assignedValue->left, $rawWrites) || $this->copiesAlternateRawValue($assignedValue->right, $rawWrites);
        }

        if ($assignedValue instanceof Scalar\InterpolatedString) {
            foreach ($assignedValue->parts as $part) {
                if ($part instanceof Expr && $this->copiesAlternateRawValue($part, $rawWrites)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Selects earlier writes in the sink's scope, ordered from inner to outer when assignments are nested.
     * @param list<Stmt> $statements - Function or file statements.
     * @param FunctionLike|null $owningFunction - Scope that owns the sink.
     * @param int $outputPosition - Byte offset of the sink read.
     * @return list<Expr\Assign|Expr\AssignOp\Concat> - Selected writes in evaluation order.
     */
    private function precedingAssignments(array $statements, ?FunctionLike $owningFunction, int $outputPosition): array
    {
        $writes = [];
        foreach ((new NodeFinder())->find($statements, SecurityNodeHelper::isTaintTrackedAssignment(...)) as $candidate) {
            if (($candidate instanceof Expr\Assign || $candidate instanceof Expr\AssignOp\Concat)
                && $candidate->getStartFilePos() >= 0 && $candidate->getEndFilePos() < $outputPosition
                && $this->enclosingFunctionLike($candidate) === $owningFunction) {
                $writes[] = $candidate;
            }
        }
        usort(
            $writes,
            static fn(Node $left, Node $right): int => [$left->getEndFilePos(), -$left->getStartFilePos()] <=> [$right->getEndFilePos(), -$right->getStartFilePos()],
        );

        return $writes;
    }

    /**
     * Finds the raw write that a literal default in another arm leaves visible at the output.
     *
     * @param Expr\Assign $assignment - Later write that would otherwise clear taint.
     * @param Expr|null $rawWrite - Earlier write of raw request data to the same local, when known.
     * @param array<int, true> $sinkAncestorIds - Enclosing nodes of the output.
     * @return Expr|null - The earlier write when it can still reach the output.
     */
    private function rawWriteFromAlternateBranch(Expr\Assign $assignment, ?Expr $rawWrite, array $sinkAncestorIds): ?Expr
    {
        $branch = $this->statementHolding($assignment)?->getAttribute('parent');
        if ($rawWrite === null || !($branch instanceof Stmt\Else_ || $branch instanceof Stmt\ElseIf_)) {
            return null;
        }

        $conditional = $branch->getAttribute('parent');
        if (!$conditional instanceof Stmt\If_ || isset($sinkAncestorIds[spl_object_id($conditional)])) {
            return null;
        }

        $assignedValue = $assignment->expr;
        while ($assignedValue instanceof Expr\Assign) {
            $assignedValue = $assignedValue->expr;
        }
        if (!$this->isLiteralChoice($assignedValue)) {
            return null;
        }

        $rawAncestors = SecurityNodeHelper::ancestorIdsWithin($rawWrite, null);

        return isset($rawAncestors[spl_object_id($conditional)]) && !isset($rawAncestors[spl_object_id($branch)])
            && !$this->rawBranchReturns($rawWrite, $conditional)
            ? $rawWrite
            : null;
    }

    /**
     * Checks whether the raw branch returns before a sink after the conditional.
     * @param Expr $rawWrite - Origin of the raw value.
     * @param Stmt\If_ $conditional - Conditional that contains the raw branch.
     * @return bool - True when the raw value's branch ends with a direct return or exit.
     */
    private function rawBranchReturns(Expr $rawWrite, Stmt\If_ $conditional): bool
    {
        $child = $rawWrite;
        while (($parent = $child->getAttribute('parent')) instanceof Node && $parent !== $conditional) {
            $child = $parent;
        }

        $body = $child instanceof Stmt\ElseIf_ || $child instanceof Stmt\Else_ ? $child->stmts : $conditional->stmts;
        $last = $body[array_key_last($body)] ?? null;

        return $last instanceof Stmt\Return_ || ($last instanceof Stmt\Expression && $last->expr instanceof Expr\Exit_);
    }

    /**
     * Reports whether an assignment's right-hand side carries raw request data, directly or from another tainted local.
     *
     * @param Expr                $assignedValue - Right-hand side of the assignment.
     * @param array<string, true|Expr> $taintedLocals - Locals already holding raw request data.
     * @param bool                $isJsonResponse - Whether the response is JSON, so json_encode() output counts as safe.
     * @param bool                $allowServerSoftware - Whether the file only reads server metadata.
     * @param bool                $allowScalarResults - Whether a comparison, count or literal-choice ternary also counts as safe.
     *
     * @return bool - True when a superglobal or tainted local reaches the value unescaped.
     */
    private function carriesRawRequestData(
        Expr $assignedValue,
        array $taintedLocals,
        bool $isJsonResponse,
        bool $allowServerSoftware,
        bool $allowScalarResults = true,
    ): bool
    {
        // Check direct request superglobals on the right-hand side of the assignment first.
        foreach ($this->requestInputLeaves($assignedValue, $allowServerSoftware) as $requestInput) {
            // Unless an escaper or other neutraliser wraps it first.
            if (!$this->isMadeSafeBefore($requestInput, $assignedValue, $isJsonResponse, $allowScalarResults)) {
                return true;
            }
        }

        // Copying a tainted local, such as `$label = 'Hi ' . $name`, carries its request data forward.
        foreach ($this->variableLeaves($assignedValue) as $variable) {
            // Unless an escaper or other neutraliser wraps it first.
            if (is_string($variable->name) && isset($taintedLocals[$variable->name])
                && !$this->isMadeSafeBefore($variable, $assignedValue, $isJsonResponse, $allowScalarResults)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reports whether the rule recognizes a safe wrapper between a request value and the enclosing printed or assigned value.
     *
     * @param Node $requestValue   - Superglobal or tainted local inside the printed or assigned value.
     * @param Node $outerValue     - The printed or assigned value that bounds the climb.
     * @param bool $isJsonResponse - Whether the response is JSON, so json_encode() output counts as safe.
     * @param bool $allowScalarResults - Whether a comparison, count or literal-choice ternary also counts as safe.
     *
     * @return bool - True when a recognized safe wrapper is found before or at the bound.
     */
    private function isMadeSafeBefore(Node $requestValue, Node $outerValue, bool $isJsonResponse, bool $allowScalarResults = true): bool
    {
        $current = $requestValue;
        $child   = $requestValue;

        while ($current instanceof Node) {
            // Stop as soon as an enclosing escaper, cast, probe, JSON encoder or allowed scalar result neutralises the request value.
            if ($current !== $requestValue && ($this->makesValueSafe($current, $child, $isJsonResponse)
                || ($allowScalarResults && $this->returnsScalarResult($current, $child)))
            ) {
                return true;
            }

            // Do not climb past the printed or assigned root expression being evaluated.
            if ($current === $outerValue) {
                break;
            }

            $child   = $current;
            $parent  = $current->getAttribute('parent');
            $current = $parent instanceof Node ? $parent : null;
        }

        return false;
    }

    /**
     * Reports whether the rule accepts a wrapper as safe for a request value.
     * Formatters qualify only for their first positional argument; JSON encoding requires a JSON response.
     *
     * @param Node $wrapper - Ancestor of the request value.
     * @param Node $child - The node the climb came through, so a call can tell which argument holds the value.
     * @param bool $isJsonResponse - Whether the response is JSON, so json_encode() output counts as safe.
     *
     * @return bool - True for a listed escaper, int/float/bool cast, isset/empty or qualifying formatter/JSON call; false otherwise.
     */
    private function makesValueSafe(Node $wrapper, Node $child, bool $isJsonResponse): bool
    {
        // An escaper or cast rewrites the value, and isset() or empty() turns it into a boolean.
        if ($this->isHtmlEscaperCall($wrapper) || $this->isNumericCast($wrapper) || $wrapper instanceof Expr\Isset_ || $wrapper instanceof Expr\Empty_) {
            return true;
        }

        $functionName = $wrapper instanceof Expr\FuncCall ? SecurityNodeHelper::globalFunctionName($wrapper) : null;
        // Only the number comes out as digits; number_format()'s separator arguments are printed exactly as given.
        if ($wrapper instanceof Expr\FuncCall && in_array($functionName, self::NUMERIC_FORMATTERS, true)) {
            return $child instanceof Node\Arg && $child->name === null && ($wrapper->args[0] ?? null) === $child;
        }

        // JSON text holds no markup a browser runs only when the response says it is JSON.
        return $isJsonResponse && $functionName === 'json_encode';
    }

    /**
     * Reports whether an assignment is a plain statement in the same statement list as the output, so no branch or loop separates them.
     *
     * @param Expr\Assign $assignment - Candidate overwrite of a tainted local.
     * @param Expr $printedValue - Value reaching the output.
     *
     * @return bool - True for a direct sibling write; false when the write is nested in a branch, loop or larger expression.
     */
    private function isDirectOverwriteBefore(Expr\Assign $assignment, Expr $printedValue): bool
    {
        $statement = $assignment->getAttribute('parent');
        $output = $this->statementHolding($printedValue);

        return $statement instanceof Stmt\Expression && $statement->expr === $assignment
            && $output !== null && $statement !== $output
            && $statement->getAttribute('parent') === $output->getAttribute('parent');
    }

    /**
     * Reports whether a wrapper produces a comparison result, a known scalar result, or a choice between two literals.
     *
     * @param Node $wrapper - Enclosing expression.
     * @param Node $child - Expression the taint reached the wrapper through.
     *
     * @return bool - True when the wrapper returns a result without copying the input text.
     */
    private function returnsScalarResult(Node $wrapper, Node $child): bool
    {
        // `$_GET['debug'] ? 'on' : 'off'` prints only a literal; request data in a branch, or the `?:` shorthand, still reaches the output.
        if ($wrapper instanceof Expr\Ternary) {
            return $wrapper->cond === $child && $this->isLiteralChoice($wrapper->if) && $this->isLiteralChoice($wrapper->else);
        }
        if ($wrapper instanceof Expr\FuncCall) {
            return in_array(SecurityNodeHelper::resolvedFunctionName($wrapper), self::SCALAR_RESULT_FUNCTIONS, true);
        }

        return $wrapper instanceof Expr\BinaryOp\Equal || $wrapper instanceof Expr\BinaryOp\NotEqual
            || $wrapper instanceof Expr\BinaryOp\Identical || $wrapper instanceof Expr\BinaryOp\NotIdentical
            || $wrapper instanceof Expr\BinaryOp\Smaller || $wrapper instanceof Expr\BinaryOp\SmallerOrEqual
            || $wrapper instanceof Expr\BinaryOp\Greater || $wrapper instanceof Expr\BinaryOp\GreaterOrEqual
            || $wrapper instanceof Expr\BinaryOp\Spaceship;
    }

    /**
     * Identifies explicitly written scalar choices with no interpolated value or constant lookup.
     *
     * @param Expr|null $choice - Branch of a ternary; null for the `?:` shorthand, which returns the tested value itself.
     *
     * @return bool - True for a string, numeric, boolean or null literal.
     */
    private function isLiteralChoice(?Expr $choice): bool
    {
        return $choice instanceof Scalar\String_ || $choice instanceof Scalar\Int_ || $choice instanceof Scalar\Float_
            || ($choice instanceof Expr\ConstFetch && $this->isLiteralConstant($choice->name));
    }

    /**
     * Checks the built-in true, false and null spellings after resolving any imported aliases.
     *
     * @param Name $name - Name in a constant expression.
     *
     * @return bool - True for a literal keyword.
     */
    private function isLiteralConstant(Name $name): bool
    {
        $resolved = $name->getAttribute('resolvedName', $name);

        return $resolved instanceof Name && !$resolved->isRelative()
            && in_array($resolved->toLowerString(), ['true', 'false', 'null'], true);
    }

    /**
     * Returns the statement that holds an output expression, such as the `$n = printf(...);` around a printf() call.
     *
     * @param Node $outputNode - A print expression or printf() call.
     *
     * @return Stmt|null - the nearest statement ancestor; null when the node has none
     */
    private function statementHolding(Node $outputNode): ?Stmt
    {
        $ancestor = $outputNode->getAttribute('parent');

        while ($ancestor instanceof Node && !$ancestor instanceof Stmt) {
            $ancestor = $ancestor->getAttribute('parent');
        }

        return $ancestor instanceof Stmt ? $ancestor : null;
    }

    /**
     * Reports whether preceding sibling statements support the rule's conservative JSON-response classification.
     *
     * @param Stmt|null    $outputStatement - Statement that holds the output; null when none was found.
     * @param AnalysisUnit $analysisUnit - Parsed file whose root statements hold output written at file scope.
     *
     * @return bool - true when a direct earlier JSON Content-Type is not followed by a header that could replace it; false otherwise
     */
    private function answersWithJson(?Stmt $outputStatement, AnalysisUnit $analysisUnit): bool
    {
        $holder          = $outputStatement?->getAttribute('parent');
        $statementBlocks = $holder instanceof Node
            ? array_filter(array_map(static fn(string $name): mixed => $holder->{$name}, $holder->getSubNodeNames()), 'is_array')
            : [$analysisUnit->statements];
        $owningFunction   = $outputStatement === null ? null : $this->enclosingFunctionLike($outputStatement);
        $isJson           = false;
        $hasOutputStarted = false;
        // Locate the sibling statement list that actually contains the output statement.
        foreach ($statementBlocks as $statementBlock) {
            // Other blocks of the same holder, such as the else branch, do not run before this output.
            if (!in_array($outputStatement, $statementBlock, true)) {
                continue;
            }

            // Walk the statements before the output in order, tracking the latest content type and whether body output already started.
            foreach ($statementBlock as $earlierStatement) {
                // This heuristic credits only headers that appear before the output statement.
                if ($earlierStatement === $outputStatement) {
                    break;
                }

                // Only a statement node can hold a header() or output call; an empty slot in the block holds nothing.
                if (!$earlierStatement instanceof Node) {
                    continue;
                }

                // Once response output has already started, later header() calls cannot switch the response into JSON.
                if (!$hasOutputStarted) {
                    $isJson = $this->updatedJsonStateForStatement($earlierStatement, $owningFunction, $isJson);
                }

                // Record when an earlier statement emits body output or flushes headers so later header() calls cannot turn JSON on.
                if ($this->statementStartsResponseOutput($earlierStatement, $owningFunction)) {
                    $hasOutputStarted = true;
                }
            }
        }

        return $isJson;
    }

    /**
     * Applies every same-function `header()` call inside one statement to the running JSON-response classification.
     *
     * @param Node              $statement      - Earlier statement inspected for `header()` calls.
     * @param FunctionLike|null $owningFunction - Function enclosing the inspected output, or null at file scope.
     * @param bool              $isJson         - Whether the response was classified as JSON before this statement.
     *
     * @return bool - Updated JSON-response classification after applying the statement's `header()` calls.
     */
    private function updatedJsonStateForStatement(Node $statement, ?FunctionLike $owningFunction, bool $isJson): bool
    {
        // Inspect every function call inside the statement to catch direct or branch-nested header() calls.
        foreach ((new NodeFinder())->findInstanceOf($statement, Expr\FuncCall::class) as $call) {
            // A header() inside a nested function runs only if that function is called.
            if (SecurityNodeHelper::globalFunctionName($call) !== 'header' || $this->enclosingFunctionLike($call) !== $owningFunction) {
                continue;
            }

            // A header() nested in a branch may not run, so it can switch JSON off but never on.
            $isJsonAfterCall = $this->isJsonAfterHeader($call, $isJson);
            $isJson          = $statement instanceof Stmt\Expression && $statement->expr === $call ? $isJsonAfterCall : $isJson && $isJsonAfterCall;
        }

        return $isJson;
    }

    /**
     * Reports whether an earlier statement in the same function can emit response body output or flush headers.
     *
     * @param Node              $statement      - Statement appearing before the inspected output.
     * @param FunctionLike|null $owningFunction - Function enclosing the inspected output, or null at file scope.
     *
     * @return bool - True when the statement directly outputs or flushes in the same function; false otherwise.
     */
    private function statementStartsResponseOutput(Node $statement, ?FunctionLike $owningFunction): bool
    {
        $outputNodes = (new NodeFinder())->find(
            [$statement],
            fn (Node $candidate): bool => $this->enclosingFunctionLike($candidate) === $owningFunction
                && (
                    $candidate instanceof Stmt\Echo_
                    || $candidate instanceof Stmt\InlineHTML
                    || $candidate instanceof Expr\Print_
                    || ($candidate instanceof Expr\FuncCall && in_array(SecurityNodeHelper::globalFunctionName($candidate), ['printf', 'vprintf', 'flush', 'ob_flush', 'readfile', 'fpassthru'], true))
                ),
        );

        return $outputNodes !== [];
    }

    /**
     * Updates the rule's JSON-response classification after one header() call.
     *
     * @param Expr\FuncCall $headerCall - A header() call before the output.
     * @param bool          $wasJson - Whether the response was JSON before this call.
     *
     * @return bool - true after a JSON Content-Type literal; false after any other Content-Type or a header the scan cannot read
     */
    private function isJsonAfterHeader(Expr\FuncCall $headerCall, bool $wasJson): bool
    {
        $headerLine = SecurityNodeHelper::sinkArgumentValue($headerCall, 0);
        // A computed header, such as header('Content-Type: ' . $type), could set any content type.
        if (!$headerLine instanceof Scalar\String_) {
            return false;
        }

        // Treat application/json and +json media-type literals, such as application/problem+json, as JSON responses.
        if (preg_match('~^\s*content-type\s*:\s*application/([\w.+-]*\+)?json\b~i', $headerLine->value) === 1) {
            return true;
        }

        // Treat another literal Content-Type as replacing JSON; a different literal header preserves the earlier classification.
        return $wasJson && preg_match('/^\s*content-type\s*:/i', $headerLine->value) !== 1;
    }

    /**
     * Finds a top-level guard that stops non-command-line SAPIs and whether any executable statement precedes it.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file whose top-level statements are searched.
     *
     * @return array{endOffset: int, hasEarlierExecutableCode: bool}|null - Guard metadata; null when no recognized guard exists.
     */
    private function commandLineGuard(AnalysisUnit $analysisUnit): ?array
    {
        $hasEarlierExecutableCode = false;

        // Only top-level guards contribute to this file-position heuristic.
        foreach ($analysisUnit->statements as $statement) {
            $isGuard = $statement instanceof Stmt\If_ && $statement->elseifs === [] && $statement->else === null
                && $this->isNotCommandLineTest($statement->cond) && $this->alwaysStopsScript($statement->stmts);
            // The first recognized guard sets the boundary used for later output nodes.
            if ($isGuard) {
                return [
                    'endOffset' => $statement->getEndFilePos(),
                    'hasEarlierExecutableCode' => $hasEarlierExecutableCode,
                ];
            }

            // Track whether executable top-level statements ran before the guard and could call hoisted functions declared later.
            if (!$this->isNonExecutableDeclaration($statement)) {
                $hasEarlierExecutableCode = true;
            }
        }

        return null;
    }

    /**
     * Reports whether a top-level statement only declares symbols or directives and executes no code before a CLI guard.
     *
     * @param Stmt $statement - Top-level statement appearing before the CLI guard.
     *
     * @return bool - True for declarations and no-ops that cannot invoke a hoisted function; false for executable statements.
     */
    private function isNonExecutableDeclaration(Stmt $statement): bool
    {
        return $statement instanceof Stmt\Declare_
            || $statement instanceof Stmt\Namespace_
            || $statement instanceof Stmt\Use_
            || $statement instanceof Stmt\GroupUse
            || $statement instanceof Stmt\Const_
            || $statement instanceof Stmt\Function_
            || $statement instanceof Stmt\ClassLike
            || $statement instanceof Stmt\Nop;
    }

    /**
     * Reports whether a condition compares the SAPI with 'cli' using != or !==.
     *
     * @param Expr $condition - Guard condition.
     *
     * @return bool - True for either operand order with PHP_SAPI or php_sapi_name(); false for other forms.
     */
    private function isNotCommandLineTest(Expr $condition): bool
    {
        // Only negative comparisons (`!=` or `!==`) express "stop when not running in CLI".
        if (!$condition instanceof Expr\BinaryOp\NotIdentical && !$condition instanceof Expr\BinaryOp\NotEqual) {
            return false;
        }

        // Accept either operand order (`PHP_SAPI !== 'cli'` or `'cli' !== PHP_SAPI`).
        foreach ([[$condition->left, $condition->right], [$condition->right, $condition->left]] as [$literal, $sapiSide]) {
            $namesSapi = SecurityNodeHelper::constantName($sapiSide) === 'PHP_SAPI'
                || ($sapiSide instanceof Expr\FuncCall && SecurityNodeHelper::globalFunctionName($sapiSide) === 'php_sapi_name');

            // Match only an explicit `'cli'` literal paired with PHP_SAPI or php_sapi_name().
            if ($namesSapi && $literal instanceof Scalar\String_ && $literal->value === 'cli') {
                return true;
            }
        }

        return false;
    }

    /**
     * Reports whether a guard body prevents later statements in the guarded file from running.
     *
     * @param array<Stmt> $guardBody - Statements inside the guard.
     *
     * @return bool - true when the last statement throws, exits or returns; false for an empty or non-stopping body
     */
    private function alwaysStopsScript(array $guardBody): bool
    {
        $lastStatement = end($guardBody);

        return $lastStatement instanceof Stmt\Return_
            || ($lastStatement instanceof Stmt\Expression && ($lastStatement->expr instanceof Expr\Throw_ || $lastStatement->expr instanceof Expr\Exit_));
    }

    /**
     * Reports whether the rule classifies an output as command-line-only because a top-level CLI guard dominates it.
     * Hoisted functions declared after the guard stay reportable when executable top-level code ran before the guard.
     *
     * @param Node                                                        $outputNode       - Echo, print or printf() call.
     * @param array{endOffset: int, hasEarlierExecutableCode: bool}|null $commandLineGuard - Recognized guard metadata; null when absent.
     *
     * @return bool - True when the guard dominates the output; false without a guard, before it, or in a callable reachable earlier.
     */
    private function runsOnlyFromCommandLine(Node $outputNode, ?array $commandLineGuard): bool
    {
        // Without a guard, or before the guard ends, web requests can reach this output.
        if ($commandLineGuard === null || $outputNode->getStartFilePos() <= $commandLineGuard['endOffset']) {
            return false;
        }

        // Top-level code before the guard can call a hoisted function declared below the guard, so keep function outputs reportable.
        if ($commandLineGuard['hasEarlierExecutableCode'] && $this->enclosingFunctionLike($outputNode) !== null) {
            return false;
        }

        return true;
    }

    /**
     * Reports whether a node is a call to one of the escaper or encoder functions.
     *
     * @param Node $node - Wrapper around a request value.
     *
     * @return bool - true for a global call to a listed escaper, encoder or converter; false for any other node
     */
    private function isHtmlEscaperCall(Node $node): bool
    {
        // Only a function call can invoke one of the recognized HTML/URL/scalar escaping functions.
        if (!$node instanceof Expr\FuncCall) {
            return false;
        }

        if (SecurityNodeHelper::resolvedFunctionName($node) === 'esc_textarea') {
            return true;
        }

        $functionName = SecurityNodeHelper::globalFunctionName($node);

        // A namespaced or computed callee is not trusted, even with a familiar name.
        return $functionName !== null && in_array($functionName, self::ESCAPER_FUNCTIONS, true);
    }

    /**
     * Reports whether a node is an int, float or bool cast, which leaves no markup to print.
     *
     * @param Node $node - Wrapper around a request value.
     *
     * @return bool - true for an int, float or bool cast; false for any other node
     */
    private function isNumericCast(Node $node): bool
    {
        return $node instanceof Expr\Cast\Int_
               || $node instanceof Expr\Cast\Double
               || $node instanceof Expr\Cast\Bool_;
    }

    /**
     * Checks whether the file only reads server fields before treating the server identification string as metadata.
     * @param AnalysisUnit $analysisUnit - Parsed file supplying every visible access to the server array.
     * @return bool - True when a literal SERVER_SOFTWARE read is present and the file supplies no possible overwrite.
     */
    private function hasReadOnlyServerSoftware(AnalysisUnit $analysisUnit): bool
    {
        $foundMetadata = false;
        foreach (NodeIndex::nodesOf($analysisUnit, Expr\Variable::class) as $variable) {
            if (!is_string($variable->name) || $variable->name === 'GLOBALS') {
                return false;
            }
            if ($variable->name !== '_SERVER') {
                continue;
            }
            $access = $this->serverField($variable);
            if ($access === null || !$this->readsServerField($access)) {
                return false;
            }
            $foundMetadata = $foundMetadata || $this->identifiesServerSoftware($access);
        }
        if (!$foundMetadata || NodeIndex::nodesOfAny($analysisUnit, [Expr\Include_::class, Expr\Eval_::class]) !== []) {
            return false;
        }
        foreach (NodeIndex::nodesOf($analysisUnit, Expr\FuncCall::class) as $call) {
            if ((SecurityNodeHelper::resolvedFunctionName($call) ?? SecurityNodeHelper::globalFunctionName($call)) === 'extract') {
                return false;
            }
        }
        return true;
    }

    /**
     * Finds the direct field access for a server-array variable.
     * @param Expr\Variable $variable - Superglobal variable to inspect.
     * @return Expr\ArrayDimFetch|null - The direct access, or null when the entire array is used.
     */
    private function serverField(Expr\Variable $variable): ?Expr\ArrayDimFetch
    {
        $parent = $variable->getAttribute('parent');

        return $parent instanceof Expr\ArrayDimFetch && $parent->var === $variable ? $parent : null;
    }

    /**
     * Checks whether the field is the literal server identification key.
     * @param Expr\ArrayDimFetch $field - Direct field of the server array.
     * @return bool - True for SERVER_SOFTWARE with an exact string key.
     */
    private function identifiesServerSoftware(Expr\ArrayDimFetch $field): bool
    {
        return $field->dim instanceof Scalar\String_ && $field->dim->value === 'SERVER_SOFTWARE';
    }

    /**
     * Recognizes field reads that cannot write the server array or take a reference to a field.
     * @param Expr\ArrayDimFetch $field - Field access found in the file.
     * @return bool - True for a direct value operation, an output sink or the value of a plain assignment.
     */
    private function readsServerField(Expr\ArrayDimFetch $field): bool
    {
        $parent = $field->getAttribute('parent');
        if ($parent instanceof Node\Arg) {
            $call = $parent->getAttribute('parent');

            return !$parent->byRef && $call instanceof Expr\FuncCall
                && in_array(SecurityNodeHelper::resolvedFunctionName($call), self::PRINTF_SINKS, true);
        }

        return $parent instanceof Stmt\Echo_ || $parent instanceof Expr\Print_
            || $parent instanceof Expr\BinaryOp || $parent instanceof Expr\Cast
            || ($parent instanceof Expr\Assign && $parent->expr === $field);
    }

    /**
     * Lists the request superglobals, such as `$_GET`, inside an expression.
     *
     * @param Node $expression - Printed or assigned value to search.
     * @param bool $allowServerSoftware - Whether the file only reads server metadata.
     *
     * @return list<Expr\Variable> - request superglobal variables found; empty when the expression reads no request input
     */
    private function requestInputLeaves(Node $expression, bool $allowServerSoftware): array
    {
        $requestInputs = [];

        // Filter the expression's variable leaves down to PHP request superglobals (`$_GET`, `$_POST`, etc.).
        foreach ($this->variableLeaves($expression) as $variable) {
            if ($allowServerSoftware && $variable->name === '_SERVER') {
                $field = $this->serverField($variable);
                if ($field !== null && $this->identifiesServerSoftware($field)) {
                    continue;
                }
            }
            // Keep only statically named request superglobals; ordinary local variables are checked separately.
            if (is_string($variable->name) && in_array($variable->name, SecurityNodeHelper::userInputSuperglobals(), true)) {
                $requestInputs[] = $variable;
            }
        }

        return $requestInputs;
    }

    /**
     * Lists every variable inside an expression.
     *
     * @param Node $expression - Printed or assigned value to search.
     *
     * @return list<Expr\Variable> - every variable in the expression, in finder order; empty when it has none
     */
    private function variableLeaves(Node $expression): array
    {
        $variables = [];

        // Collect every variable node referenced anywhere inside the printed or assigned expression.
        foreach ((new NodeFinder())->find($expression, static fn(Node $candidate): bool => $candidate instanceof Expr\Variable) as $variable) {
            // The finder returns loosely typed nodes, so confirm each is a variable.
            if ($variable instanceof Expr\Variable) {
                $variables[] = $variable;
            }
        }

        return $variables;
    }

    /**
     * Returns the nearest function-like scope that holds a node.
     *
     * @param Node $node - Node whose nearest function-like ancestor is requested.
     *
     * @return FunctionLike|null - Nearest enclosing function-like scope, or null for top-level code.
     */
    private function enclosingFunctionLike(Node $node): ?FunctionLike
    {
        $ancestor = $node->getAttribute('parent');

        while ($ancestor instanceof Node) {
            // The nearest function-like scope bounds which locals the output can see.
            if ($ancestor instanceof FunctionLike) {
                return $ancestor;
            }

            $parent   = $ancestor->getAttribute('parent');
            $ancestor = $parent instanceof Node ? $parent : null;
        }

        return null;
    }

    /**
     * Builds the reflected-XSS finding the user sees for one output.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file supplying the reported path.
     * @param int          $line - Line of the echo, print or printf() call.
     * @param string       $sink - Output kind: echo, print, printf or vprintf.
     *
     * @return Finding - warning-level finding naming only the output kind, never the request value itself
     */
    private function xssFinding(AnalysisUnit $analysisUnit, int $line, string $sink): Finding
    {
        // Metadata names only the output kind, so the report never repeats an attacker's payload.
        return new Finding(
            ruleId:      self::ID,
            message:     sprintf('Request-derived data reaches %s output without HTML escaping; this is a reflected XSS sink.', $sink),
            filePath:    $analysisUnit->file->displayPath,
            line:        $line,
            severity:    Severity::Warning,
            pillar:      Pillar::Security,
            tier:        RuleTier::V01,
            confidence:  Confidence::Medium,
            remediation: 'Escape request data for the output context with htmlspecialchars()/htmlentities() (or e() in Blade), or cast to int/float/bool when the value is numeric.',
            metadata:    [
                             'sink' => $sink,
                         ],
        );
    }
}

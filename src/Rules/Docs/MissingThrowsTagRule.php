<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Docs;

use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Engine\Parser\SyntaxTree;
use GruffPhp\Rules\Complexity\FunctionComplexity;
use GruffPhp\Rules\Shared\NodeIndex;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use PhpParser\Node;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\NodeFinder;

/**
 * Asks authors of documented public methods and functions to tell callers which failures they need to handle.
 * Skips inherited contracts, nested scopes and throws with a matching local handler.
 */
final readonly class MissingThrowsTagRule implements RuleInterface
{
    /**
     * Stable rule identifier for missing @throws tag findings.
     */
    public const ID = 'docs.missing-throws-tag';

    /**
     * Describes the missing `@throws` tag rule for the registry and reports.
     *
     * @return RuleDefinition - Rule metadata and defaults (advisory severity, medium confidence).
     */
    public function definition(): RuleDefinition
    {
        // Advisory because an undocumented throw is a contract gap, not a defect; callers tune severity in config.
        return new RuleDefinition(
            id:                  self::ID,
            name:                'Missing @throws tag',
            pillar:              Pillar::Documentation,
            tier:                RuleTier::V01,
            defaultSeverity:     Severity::Advisory,
            confidence:          Confidence::Medium,
            falsePositiveShapes: [
                [
                    'shape' => 'A guard clause that throws for a state the author treats as unreachable, such as a LogicException behind an already-validated invariant.',
                    'mitigation' => 'Any throw in the method\'s own scope requires the tag, so document the guard as an internal invariant or restructure so the impossible state cannot throw.',
                ],
            ],
        );
    }

    /**
     * Reports a missing @throws tag when a direct throw can reach the caller.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit to inspect.
     * @param RuleContext  $ruleContext  - Unused; the rule interface requires it, and this rule reads no options or project root.
     *
     * @return list<Finding> - Findings for missing @throws documentation.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $definition = $this->definition();
        $nodeFinder = new NodeFinder();
        $nodes      = NodeIndex::nodesOfAny($analysisUnit, [ClassMethod::class, Function_::class]);

        $findings = [];


        foreach ($nodes as $node) {
            /** @var ClassMethod|Function_ $node - NodeIndex limits this scan to methods and named functions. */
            // A non-public method's contract is internal, so this rule leaves it alone.
            if ($node instanceof ClassMethod && !$node->isPublic()) {
                continue;
            }

            $docComment = $node->getDocComment();

            // An undocumented callable is owned by the missing-docblock rule.
            if ($docComment === null || str_contains($docComment->getText(), '@throws') || !$this->hasDirectThrow($node)) {
                continue;
            }

            // An inherited docblock or explicit inheritance marker exempts this method from a local @throws tag.
            if ($node instanceof ClassMethod && (new DocsInheritanceHelper())->hasInheritedContractDoc($node, $analysisUnit->statements, $nodeFinder)) {
                continue;
            }

            $symbol = FunctionComplexity::resolveSymbol($node);

            $findings[] = new Finding(
                ruleId:      $definition->id,
                message:     sprintf('%s throws but needs a @throws tag naming the exception type and the condition that triggers it (one plain-English clause; not a restatement of the exception class name).', $symbol),
                filePath:    $analysisUnit->file->displayPath,
                line:        $node->getStartLine(),
                severity:    $definition->defaultSeverity,
                pillar:      $definition->pillar,
                tier:        $definition->tier,
                confidence:  $definition->confidence,
                symbol:      $symbol,
                remediation: 'Add an `@throws SomeException Why this is raised.` tag to the docblock. This rule wants content, not boilerplate - the description should answer "what condition triggers this throw and how should the caller prepare."',
            );
        }

        return $findings;
    }

    /**
     * Both documentation rules use this check to decide which failures authors should document for callers.
     *
     * @param ClassMethod|Function_ $node - Method or function whose body is checked for escaping throws.
     *
     * @return bool - True for a direct throw without a known local handler, including a rethrow.
     */
    public function hasDirectThrow(ClassMethod|Function_ $node): bool
    {
        if (!isset(NodeIndex::bodyCounts($node)[Throw_::class])) {
            return false;
        }

        foreach ($node->stmts ?? [] as $statement) {
            if ($this->containsDirectThrow($statement, [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param Node                $node   - Node to inspect.
     * @param array<string, true> $caught - Resolved exception types handled by surrounding try blocks.
     * @return bool - True if this subtree contains an explicit throw with no known handler in this callable.
     */
    private function containsDirectThrow(Node $node, array $caught): bool
    {
        // A nested callable owns its own throws, even when invoked immediately.
        if ($node instanceof FunctionLike || $node instanceof ClassLike) {
            return false;
        }

        // Even when a catch covers this throw, evaluating the thrown expression can throw a different exception.
        if ($node instanceof Throw_ && !$this->isHandled($node, $caught)) {
            return true;
        }

        // A catch protects only its try body. Throws in a handler or finally can still reach an outer catch.
        $bodyHandlers = $caught;
        if ($node instanceof TryCatch) {
            foreach ($node->catches as $catch) {
                foreach ($catch->types as $type) {
                    $bodyHandlers[$this->resolvedType($type)] = true;
                }
            }
        }

        foreach (SyntaxTree::childFields($node) as $field) {
            $handlers = $field === 'stmts' ? $bodyHandlers : $caught;
            $children = $node->$field;
            foreach (is_array($children) ? $children : [$children] as $child) {
                if ($child instanceof Node && $this->containsDirectThrow($child, $handlers)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A catch for Throwable covers even an unknown value. Narrower catches need a named exception the rule can match.
     *
     * @param Throw_              $throw  - Throw expression in the callable being documented.
     * @param array<string, true> $caught - Active catch types, keyed by lowercase qualified name.
     * @return bool - True when a surrounding handler covers the thrown value.
     */
    private function isHandled(Throw_ $throw, array $caught): bool
    {
        if (isset($caught['throwable'])) {
            return true;
        }
        if ($caught === [] || !$throw->expr instanceof New_ || !$throw->expr->class instanceof Name) {
            return false;
        }

        $type = $this->resolvedType($throw->expr->class);
        if (isset($caught[$type])) {
            return true;
        }
        // Only check inheritance for built-in exceptions. Determining a project's class hierarchy here could run its autoloader.
        if (class_exists($type, false) && (new \ReflectionClass($type))->isInternal()) {
            foreach ($caught as $handler => $_) {
                if (is_a($type, $handler, true)) {
                    return true;
                }
            }

            return false;
        }

        // `catch (\Exception)` takes every project exception. Only a class from PHP's Error family passes it by.
        return isset($caught['exception']) && !str_ends_with($type, 'error');
    }

    /**
     * @param Name $name - Exception type as written in the throw or catch.
     * @return string - Lowercase class name after resolving namespace imports.
     */
    private function resolvedType(Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');
        return ($resolved instanceof Name ? $resolved : $name)->toLowerString();
    }
}

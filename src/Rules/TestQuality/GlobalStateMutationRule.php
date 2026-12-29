<?php

declare(strict_types=1);

namespace GruffPhp\Rules\TestQuality;

use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Engine\Project\PhpUnitConfigDiscovery;
use GruffPhp\Rules\Shared\NodeIndex;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Flags indexed superglobal writes and listed state-function calls in PHPUnit tests without inferred cleanup.
 * Hooks are not checked for restoration, so findings identify possible leaks rather than proving them.
 * State restored in a `finally` of the same test, or isolated by PHPUnit, cannot reach the next test and is not reported.
 * Pest scopes are skipped. Findings are warnings with medium confidence.
 */
final readonly class GlobalStateMutationRule implements RuleInterface
{
    /**
     * Stable identifier for the global-state mutation rule.
     */
    public const ID = 'test-quality.global-state-mutation';

    /**
     * Superglobal names that represent mutable process-wide state.
     */
    private const SUPERGLOBALS = ['_GET', '_POST', '_REQUEST', '_SERVER', '_ENV', '_COOKIE', '_FILES', 'GLOBALS'];

    /**
     * Functions that mutate PHP process or environment state.
     */
    private const STATE_FUNCTIONS = ['putenv', 'ini_set', 'error_reporting', 'date_default_timezone_set'];

    /**
     * PHPUnit settings that run a test in a process of its own, as attribute or annotation names.
     */
    private const OWN_PROCESS = ['RunInSeparateProcess', 'RunTestsInSeparateProcesses'];

    /**
     * Takes the reader for the project's PHPUnit configuration.
     *
     * @param PhpUnitConfigDiscovery $discovery - Finds and caches phpunit.xml per project root.
     */
    public function __construct(private PhpUnitConfigDiscovery $discovery = new PhpUnitConfigDiscovery())
    {
    }

    /**
     * Describes the global-state-mutation rule for the registry and reports.
     *
     * @return RuleDefinition - Rule metadata with warning severity and medium confidence defaults.
     */
    public function definition(): RuleDefinition
    {
        return new RuleDefinition(
            id:              self::ID,
            name:            'Global state mutation in test',
            pillar:          Pillar::TestQuality,
            tier:            RuleTier::V01,
            defaultSeverity: Severity::Warning,
            confidence:      Confidence::Medium,
            falsePositiveShapes: [
                [
                    'shape'      => 'A test that restores the mutated value inline at the end of its own body, in a class that declares no tearDown or #[After] hook.',
                    'mitigation' => 'Only a cleanup hook on the class or its visible parents clears the finding, so move the restore into tearDown or an #[After] method.',
                ],
            ],
        );
    }

    /**
     * Reports test scopes with tracked indexed superglobal assignments or function-call names when cleanup inference does not suppress scanning.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit to inspect.
     * @param RuleContext  $ruleContext - Supplies the project root that holds the PHPUnit configuration.
     *
     * @return list<Finding> - Findings for tracked mutation syntax in scopes not suppressed by cleanup inference.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $findings      = [];
        $cleanupCache  = [];
        $classesByName = $this->classesByName($analysisUnit);


        foreach (TestQualityNodeHelper::testScopes($analysisUnit) as $scope) {

            if (!$this->shouldCheckScopeCleanup($scope, $cleanupCache, $classesByName)) {
                continue;
            }

            $cleanup      = $this->finallyRestorations($scope);
            $superglobals = $this->superglobalFindings($analysisUnit, $scope, $cleanup);
            $functions    = $this->stateFunctionFindings($analysisUnit, $scope, $cleanup);
            // Most tests change nothing global, so only the others are checked for something that undoes the change.
            if (($superglobals === [] && $functions === []) || $this->phpUnitSetting($scope->node, self::OWN_PROCESS) === true) {
                continue;
            }

            // PHPUnit can copy the superglobals before each test and put them back afterwards.
            if ($superglobals !== [] && $this->backsUpGlobals($scope->node, $ruleContext->projectRoot)) {
                $superglobals = [];
            }

            array_push($findings, ...$superglobals, ...$functions);
        }

        return $findings;
    }

    /**
     * Indexes unconditional restores by their finally block and by the expression immediately before its try.
     *
     * @param TestQualityScope $scope - Test whose try statements are inspected.
     *
     * @return array<int, array<string, true>> - State keys restored directly in each block.
     */
    private function finallyRestorations(TestQualityScope $scope): array
    {
        $blocks = [];
        foreach ((new NodeFinder())->findInstanceOf($scope->statements, Stmt\Finally_::class) as $finally) {
            $keys = [];
            foreach ($finally->stmts as $statement) {
                $keys += array_fill_keys($this->resetTargets($statement), true);
            }
            $blocks[spl_object_id($finally)] = $keys;
            $try = $finally->getAttribute('parent');
            $holder = $try instanceof Stmt\TryCatch ? $try->getAttribute('parent') : null;
            $siblings = $holder instanceof Node ? ($holder->stmts ?? null) : null;
            $index = is_array($siblings) ? array_search($try, $siblings, true) : false;
            $previous = is_int($index) ? ($siblings[$index - 1] ?? null) : null;
            if ($previous instanceof Stmt\Expression) {
                $blocks[spl_object_id($previous->expr)] = $keys;
            }
        }
        return $blocks;
    }

    /**
     * Reads just a direct reset, so an uncalled closure or conditional cleanup grants no exemption.
     *
     * @param Stmt $statement - Statement directly inside finally.
     *
     * @return list<string> - Literal settings and array elements this operation restores.
     */
    private function resetTargets(Stmt $statement): array
    {
        if ($statement instanceof Stmt\Unset_) {
            return array_values(array_filter(array_map($this->arrayTarget(...), $statement->vars), is_string(...)));
        }
        $expr = $statement instanceof Stmt\Expression ? $statement->expr : null;
        $key = match (true) {
            $expr instanceof Expr\FuncCall => $this->stateTarget($expr, true),
            $expr instanceof Expr\Assign && $expr->expr instanceof Expr\Variable => $this->arrayTarget($expr->var),
            default => null,
        };
        return $key === null ? [] : [$key];
    }

    /**
     * Identifies a tracked superglobal or one of its literal elements.
     *
     * @param Expr $target - Assignment or unset target.
     *
     * @return string|null - Encoded element path, whole-array name or null for a dynamic element.
     */
    private function arrayTarget(Expr $target): ?string
    {
        if ($target instanceof Expr\Variable && is_string($target->name)) {
            return in_array($target->name, self::SUPERGLOBALS, true) ? $target->name : null;
        }
        if (!$target instanceof Expr\ArrayDimFetch) {
            return null;
        }
        $base = $this->arrayTarget($target->var);
        $key = TestQualityNodeHelper::literalValue($target->dim);
        return $base !== null && (is_int($key) || is_string($key)) ? $base . '/' . rawurlencode((string)$key) : null;
    }

    /**
     * Identifies the setting affected by a process-state call.
     *
     * @param Expr\FuncCall $call - The original state change or proposed cleanup.
     * @param bool $restoring - Accept only a reset or a write of a saved value for cleanup.
     *
     * @return string|null - Exact setting or null when the affected state or restoration is unknown.
     */
    private function stateTarget(Expr\FuncCall $call, bool $restoring): ?string
    {
        $name = TestQualityNodeHelper::functionName($call);
        $arguments = $this->passedArguments($call);
        $argument = $arguments[0]->value ?? null;
        if ($name === 'ini_restore' || $name === 'ini_set') {
            $key = TestQualityNodeHelper::literalValue($argument);
            $setting = $arguments[1]->value ?? null;
            return is_string($key) && (!$restoring || $name === 'ini_restore' || $setting instanceof Expr\Variable) ? 'ini:' . $key : null;
        }
        if ($name === 'putenv') {
            return $this->environmentTarget($argument, $restoring);
        }
        return in_array($name, ['error_reporting', 'date_default_timezone_set'], true) && $argument !== null && (!$restoring || $argument instanceof Expr\Variable) ? $name : null;
    }

    /**
     * Reads the arguments of a call that runs. `putenv(...)` and `putenv(?)` only make a callable, and PHP-Parser refuses to list theirs.
     *
     * @param Expr\FuncCall $call - Call to a tracked state function.
     *
     * @return list<Node\Arg> - Arguments in written order; empty for a callable.
     */
    private function passedArguments(Expr\FuncCall $call): array
    {
        $arguments = [];
        foreach ($call->getRawArgs() as $argument) {
            if (!$argument instanceof Node\Arg) {
                return [];
            }
            $arguments[] = $argument;
        }

        return $arguments;
    }

    /**
     * Recognizes a literal environment key, including a key joined to a saved value.
     *
     * @param Expr|null $argument - The argument to putenv.
     * @param bool $restoring - Whether a literal assignment counts only when it unsets the key.
     *
     * @return string|null - Environment state key when the argument identifies it.
     */
    private function environmentTarget(?Expr $argument, bool $restoring): ?string
    {
        $text = TestQualityNodeHelper::literalValue($argument);
        if (is_string($text) && (!$restoring || !str_contains($text, '='))) {
            return 'env:' . explode('=', $text, 2)[0];
        }
        if ($argument instanceof Expr\BinaryOp\Concat && $argument->right instanceof Expr\Variable) {
            $prefix = TestQualityNodeHelper::literalValue($argument->left);
            return is_string($prefix) && str_ends_with($prefix, '=') ? 'env:' . substr($prefix, 0, -1) : null;
        }
        return null;
    }

    /**
     * Checks only the cleanups that run for this occurrence. Nested callables have their own lifetime.
     *
     * @param Node $node - State-changing call or assignment.
     * @param string|null $target - Setting or element written.
     * @param string|null $array - Whole superglobal that may also be restored.
     * @param array<int, array<string, true>> $cleanup - Direct restorations by finally block.
     *
     * @return bool - True if an enclosing or immediately following try restores the same state.
     */
    private function isRestored(Node $node, ?string $target, ?string $array, array $cleanup): bool
    {
        if ($cleanup === []) {
            return false;
        }
        for ($child = $node; ($parent = $child->getAttribute('parent')) instanceof Node && !$parent instanceof Node\FunctionLike; $child = $parent) {
            $finally = $parent instanceof Stmt\TryCatch ? $parent->finally : null;
            if ($finally !== null) {
                $keys = $cleanup[spl_object_id($finally)] ?? [];
                if ($child === $finally) {
                    $statement = $node->getAttribute('parent');
                    $keys = $statement instanceof Stmt\Expression && $statement->getAttribute('parent') === $finally ? array_fill_keys($this->resetTargets($statement), true) : [];
                }
                if (($target !== null && isset($keys[$target])) || ($array !== null && isset($keys[$array]))) {
                    return true;
                }
            }
        }
        $adjacent = $cleanup[spl_object_id($node)] ?? [];
        return ($target !== null && isset($adjacent[$target])) || ($array !== null && isset($adjacent[$array]));
    }

    /**
     * Returns the variable that an element or a whole array belongs to, such as `_SERVER` for `$_SERVER['HTTP_HOST']`.
     *
     * @param Expr $target - Assigned or unset expression.
     *
     * @return string|null - Variable name without the dollar sign; null for a property or a dynamic name.
     */
    private function baseVariableName(Expr $target): ?string
    {
        while ($target instanceof Expr\ArrayDimFetch) {
            $target = $target->var;
        }

        return $target instanceof Expr\Variable && is_string($target->name) ? $target->name : null;
    }

    /**
     * Reports whether PHPUnit restores the superglobals after this test.
     *
     * @param Node   $test        - Test method; its own setting and its class's setting are read.
     * @param string $projectRoot - Directory that holds the PHPUnit configuration.
     *
     * @return bool - True when an attribute, an annotation or phpunit.xml turns the backup on.
     */
    private function backsUpGlobals(Node $test, string $projectRoot): bool
    {
        $config = $this->discovery->discover($projectRoot)?->root->attributes();

        return $this->phpUnitSetting($test, ['BackupGlobals']) ?? (string)$config?->backupGlobals === 'true';
    }

    /**
     * Looks for a PHPUnit setting on the test method, then on its class.
     *
     * @param Node         $test  - Test method whose class is read as well.
     * @param list<string> $names - Attribute names; the older annotations use the same words.
     *
     * @return bool|null - False when it is switched off with `false` or `disabled`; null when neither place mentions it.
     */
    private function phpUnitSetting(Node $test, array $names): ?bool
    {
        foreach ([$test, $test->getAttribute('parent')] as $owner) {
            if (!$owner instanceof Stmt\ClassMethod && !$owner instanceof Stmt\Class_) {
                continue;
            }

            $annotation = '/^[\s*\/]*@(?:' . implode('|', $names) . ')\b(\s+disabled)?/im';
            // An annotation can stand on any docblock line, as in `@backupGlobals enabled`.
            if (preg_match($annotation, $owner->getDocComment()?->getText() ?? '', $match) === 1) {
                return !isset($match[1]);
            }

            foreach (array_merge(...array_column($owner->attrGroups, 'attrs')) as $attribute) {
                if (in_array($attribute->name->getLast(), $names, true)) {
                    return TestQualityNodeHelper::literalValue($attribute->args[0]->value ?? null) !== false;
                }
            }
        }

        return null;
    }

    /**
     * Decides whether a PHPUnit scope needs scanning after cleanup inference.
     *
     * @param TestQualityScope $scope - Scope under review; Pest closures are skipped.
     * @param array<int, bool> $cleanupCache - Memo by enclosing class object id; true exempts the class from scanning.
     * @param array<string, Stmt\Class_> $classesByName - Declared classes by name, used to resolve parent cleanup hooks.
     *
     * @return bool - True for a class-owned PHPUnit scope whose class is not exempted by cleanup inference.
     */
    private function shouldCheckScopeCleanup(TestQualityScope $scope, array &$cleanupCache, array $classesByName): bool
    {
        if ($scope->isPest) {
            // Pest closures carry no class to hold a cleanup hook, so this rule has nothing to assert against them.
            return false;
        }

        $class = $scope->node->getAttribute('parent');
        if (!$class instanceof Stmt\Class_) {
            // A method outside a class cannot inherit tearDown either; skip rather than guess.
            return false;
        }

        $classKey = spl_object_id($class);

        if (!array_key_exists($classKey, $cleanupCache)) {
            $cleanupCache[$classKey] = $this->hasCleanupInClass($class, $classesByName);
        }

        // A hook or an unavailable non-TestCase parent suppresses scanning without proving restoration.
        return !$cleanupCache[$classKey];
    }

    /**
     * Builds findings for simple indexed assignments to tracked superglobals in an eligible test scope.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit; supplies the display path recorded on each finding.
     * @param TestQualityScope $scope - Scope admitted by the cleanup inference check.
     *
     * @param array<int, array<string, true>> $cleanup - Direct restorations by finally block.
     *
     * @return list<Finding> - One finding per matching assignment; empty when none match.
     */
    private function superglobalFindings(AnalysisUnit $analysisUnit, TestQualityScope $scope, array $cleanup): array
    {
        $findings = [];


        foreach (NodeIndex::descendantsOfAny($scope->node, [Expr\Assign::class]) as $assign) {
            $superglobal = $this->superglobalWriteName($assign->var);

            if ($superglobal === null || $this->isRestored($assign, $this->arrayTarget($assign->var), $superglobal, $cleanup)) {
                continue;
            }

            $findings[] = $this->finding(
                analysisUnit: $analysisUnit,
                scope:        $scope,
                line:         $assign->getStartLine(),
                message:      sprintf('%s writes to $%s without a tearDown / #[After] cleanup.', $scope->symbol, $superglobal),
                metadata:     ['variant' => 'superglobal', 'name' => $superglobal],
            );
        }

        return $findings;
    }

    /**
     * Builds findings for function calls whose names match the tracked state-function list.
     *
     * @param AnalysisUnit     $analysisUnit - Parsed unit; supplies the display path recorded on each finding.
     * @param TestQualityScope $scope        - Test scope admitted by cleanup inference; its calls are matched against the state list.
     *
     * @param array<int, array<string, true>> $cleanup - Direct restorations by finally block.
     *
     * @return list<Finding> - One finding per matching function-call name in the scope; empty when none match.
     */
    private function stateFunctionFindings(AnalysisUnit $analysisUnit, TestQualityScope $scope, array $cleanup): array
    {
        $findings = [];


        foreach (TestQualityNodeHelper::calls($scope) as $call) {
            if (!$call instanceof Expr\FuncCall) {
                continue;
            }

            $name = TestQualityNodeHelper::functionName($call);

            if ($name === null || !in_array($name, self::STATE_FUNCTIONS, true) || $this->passedArguments($call) === [] || $this->isRestored($call, $this->stateTarget($call, false), null, $cleanup)) {
                continue;
            }

            $findings[] = $this->finding(
                analysisUnit: $analysisUnit,
                scope:        $scope,
                line:         $call->getStartLine(),
                message:      sprintf('%s calls %s() without a tearDown / #[After] cleanup.', $scope->symbol, $name),
                metadata:     ['variant' => 'function', 'name' => $name],
            );
        }

        return $findings;
    }

    /**
     * Returns the tracked base name for an indexed assignment target, or null.
     *
     * @param Expr $target - Assignment target; nested array dimensions are unwrapped to the base variable.
     *
     * @return string|null - Tracked superglobal name, or null for bare, dynamic, or untracked targets.
     */
    private function superglobalWriteName(Expr $target): ?string
    {
        if (!$target instanceof Expr\ArrayDimFetch) {
            // Bare superglobal assignments are outside this rule's indexed-write check.
            return null;
        }

        $name = $this->baseVariableName($target);

        return in_array($name, self::SUPERGLOBALS, true) ? $name : null;
    }

    /**
     * Infers cleanup from a class, available ancestors, or an unavailable non-TestCase parent.
     *
     * @param Stmt\Class_ $class - Class whose methods and available ancestors are inspected.
     * @param array<string, Stmt\Class_> $classesByName - Declared classes by name, used to follow extends to a parent.
     * @param array<int, true> $visited - Object ids already walked; guards against cycles in the graph.
     *
     * @return bool - True for a recognized hook or an unavailable parent whose short name is not TestCase.
     */
    private function hasCleanupInClass(Stmt\Class_ $class, array $classesByName, array $visited = []): bool
    {
        $classId = spl_object_id($class);
        if (isset($visited[$classId])) {
            // Cycle break: a class already on the walk path contributes no new hook, so stop recursing.
            return false;
        }

        $visited[$classId] = true;


        foreach ($class->getMethods() as $classMethod) {
            $methodName = strtolower($classMethod->name->toString());

            if (in_array($methodName, ['teardown', 'teardownafterclass'], true)) {

                return true;
            }

            $doc = strtolower($classMethod->getDocComment()?->getText() ?? '');
            if (str_contains($doc, '@after') || str_contains($doc, '@afterclass')) {
                // An @after / @afterClass annotation marks an arbitrarily named cleanup hook; honour it.
                return true;
            }

            if (TestQualityNodeHelper::hasAttribute($classMethod, 'After')
                || TestQualityNodeHelper::hasAttribute($classMethod, 'AfterClass')
            ) {
                // The #[After] / #[AfterClass] attribute is the modern cleanup form; treat it the same.
                return true;
            }
        }

        if ($class->extends === null) {

            return false;
        }

        $parentName = $class->extends->toString();
        $parent     = $classesByName[$parentName] ?? $classesByName[$this->shortName($parentName)] ?? null;

        if (!$parent instanceof Stmt\Class_) {
            // Parent source is unavailable: assume cleanup exists unless it is the bare PHPUnit TestCase root.
            return !in_array($this->shortName($parentName), ['TestCase'], true);
        }


        return $this->hasCleanupInClass($parent, $classesByName, $visited);
    }

    /**
     * Indexes named classes by short name and available namespaced name.
     *
     * @param AnalysisUnit $analysisUnit - Parsed unit whose declared classes seed the lookup table.
     *
     * @return array<string, Stmt\Class_> - Named classes by short and available namespaced name; empty when none are named.
     */
    private function classesByName(AnalysisUnit $analysisUnit): array
    {
        $classes = [];


        foreach (NodeIndex::nodesOf($analysisUnit, Stmt\Class_::class) as $class) {

            if (!$class->name instanceof Node\Identifier) {
                continue;
            }

            $name           = $class->name->toString();
            $classes[$name] = $class;
            $namespacedName = $class->getAttribute('namespacedName');


            if ($namespacedName instanceof Node\Name) {
                $classes[$namespacedName->toString()] = $class;
            }
        }

        return $classes;
    }

    /**
     * Returns the final segment of a fully qualified class name.
     *
     * @param string $name - Class name to split; a trailing separator yields an empty final segment.
     *
     * @return string - The final namespace segment, which may be empty.
     */
    private function shortName(string $name): string
    {
        $parts = explode('\\', $name);

        return $parts[array_key_last($parts)] ?? $name;
    }

    /**
     * Builds the global-state-mutation finding.
     *
     * @param AnalysisUnit          $analysisUnit - Parsed unit; supplies the display path recorded on the finding.
     * @param TestQualityScope      $scope - Offending test scope; its symbol identifies the test in the finding.
     * @param int                   $line - 1-based source line of the mutation, reported to the user.
     * @param string                $message - Human-readable text naming the mutated state and the missing cleanup.
     * @param array<string, scalar> $metadata - Structured detail (variant, name) used to group or filter.
     *
     * @return Finding - the mutation report stamped with this rule's fixed pillar, tier, severity, and remediation text
     */
    private function finding(
        AnalysisUnit     $analysisUnit,
        TestQualityScope $scope,
        int              $line,
        string           $message,
        array            $metadata,
    ): Finding {
        return new Finding(
            ruleId:      self::ID,
            message:     $message,
            filePath:    $analysisUnit->file->displayPath,
            line:        $line,
            severity:    Severity::Warning,
            pillar:      Pillar::TestQuality,
            tier:        RuleTier::V01,
            confidence:  Confidence::Medium,
            symbol:      $scope->symbol,
            remediation: 'Reset the value in tearDown / #[After] or scope the change to a fixture-managed environment so the next test starts clean.',
            metadata:    $metadata,
        );
    }
}

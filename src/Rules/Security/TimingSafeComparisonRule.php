<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Security;

use GruffPhp\Engine\Parser\AnalysisUnit;
use GruffPhp\Results\Finding\Confidence;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Results\Finding\Pillar;
use GruffPhp\Results\Finding\RuleTier;
use GruffPhp\Results\Finding\Severity;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\Contracts\RuleDefinition;
use GruffPhp\Rules\Contracts\RuleInterface;
use GruffPhp\Rules\Shared\NodeIndex;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Flags an HMAC, or a hash beside a secret-looking name, compared with `==`, `===`, `!=`, `!==`, strcmp() or strcasecmp().
 *
 * These comparisons need not run in constant time. The rule traces digests through local assignments and helpers declared in the file.
 * Comparisons with constants are skipped. A plain hash can identify public content, so a finding also requires a secret-related name.
 * Runs per file at warning severity and medium confidence.
 */
final class TimingSafeComparisonRule implements RuleInterface
{
    /**
     * Stable rule identifier for timing-unsafe digest comparisons.
     */
    public const ID = 'security.timing-safe-comparison';

    /**
     * Digest evidence: none, a plain hash, or a keyed MAC; a higher value is stronger evidence.
     */
    private const NO_DIGEST = 0;

    /**
     * A plain hash, which reports only beside a secret word because hashes also identify public content.
     */
    private const HASH_DIGEST = 1;

    /**
     * An HMAC, which is keyed and so always a secret comparison.
     */
    private const MAC_DIGEST = 2;

    /**
     * Functions whose result is a keyed MAC.
     *
     * @var list<string> - Lower-case global function names.
     */
    private const MAC_FUNCTIONS = ['hash_hmac', 'sodium_crypto_auth'];

    /**
     * Functions whose result is an unkeyed hash.
     *
     * @var list<string> - Lower-case global function names.
     */
    private const HASH_FUNCTIONS = ['crypt', 'hash', 'hash_final', 'md5', 'sha1'];

    /**
     * hash() algorithms that compute a checksum rather than a cryptographic hash, so their result is never a secret digest.
     *
     * @var list<string> - Lower-case algorithm names as hash_algos() lists them.
     */
    private const CHECKSUM_ALGORITHMS = [
        'adler32', 'crc32', 'crc32b', 'crc32c', 'fnv132', 'fnv164', 'fnv1a32', 'fnv1a64', 'joaat',
        'murmur3a', 'murmur3c', 'murmur3f', 'xxh128', 'xxh3', 'xxh32', 'xxh64',
    ];

    /**
     * Functions that re-encode or trim a digest passed as their first argument, so the result is still that digest.
     *
     * @var list<string> - Lower-case global function names.
     */
    private const DIGEST_ENCODERS = ['base64_encode', 'bin2hex', 'rtrim', 'strtolower', 'strtoupper', 'strtr', 'substr', 'trim'];

    /**
     * String comparison functions with no guarantee of constant-time execution.
     *
     * @var list<string> - Lower-case global function names.
     */
    private const COMPARE_FUNCTIONS = ['strcasecmp', 'strcmp'];

    /**
     * Name words that make a plain-hash comparison a secret comparison.
     * `key` and `token` are left out on purpose: they name cache keys and pagination tokens far more often than secrets.
     *
     * @var list<string> - Lower-case words.
     */
    private const SECRET_WORDS = ['auth', 'credential', 'csrf', 'mac', 'nonce', 'otp', 'password', 'secret', 'session', 'sign', 'signature'];

    /**
     * How many locals and helpers the digest evidence follows, which also stops a self-assignment from looping.
     */
    private const MAX_RESOLUTION_DEPTH = 3;

    /**
     * Plain assignments per scope for the file being analysed, keyed by scope id and then by local name.
     *
     * @var array<int, array<string, list<Expr>>> - Assigned values; scope id 0 is file-level code.
     */
    private array $assignments = [];

    /**
     * Functions the file being analysed declares, keyed by lower-case name; the first declaration of a name wins.
     *
     * @var array<string, Stmt\Function_> - Function declarations, including conditional and nested ones.
     */
    private array $functions = [];

    /**
     * Describes the timing-safe-comparison rule for the registry and reports.
     *
     * @return RuleDefinition - Warning-level, medium-confidence security metadata, on by default, with its false-positive shapes.
     */
    public function definition(): RuleDefinition
    {
        // A non-constant-time comparison is visible in source. Whether its timing can be observed depends on the runtime.
        return new RuleDefinition(
            id:              self::ID,
            name:            'Digest compared without constant time',
            pillar:          Pillar::Security,
            tier:            RuleTier::V01,
            defaultSeverity: Severity::Warning,
            confidence:      Confidence::Medium,
            description:     'Flags ==, ===, !=, !==, strcmp() and strcasecmp() comparisons of a computed HMAC, or of a computed hash beside '
                             . 'a secret-looking name, against a value that is not a constant.',
            falsePositiveShapes: [
                [
                    'shape'      => 'A hash of public content compared beside a name that carries a secret word, such as a session cache entry\'s checksum, reports even though no secret can leak through its timing.',
                    'mitigation' => 'Rename the value so it no longer names a secret, or compare with hash_equals(), which costs nothing for public content.',
                ],
            ],
        );
    }

    /**
     * Reports each comparison that sets a secret digest against a value that is not a constant.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file whose comparisons are checked.
     * @param RuleContext  $ruleContext - Unused; the rule interface requires it, and this rule reads no options or project root.
     *
     * @return list<Finding> - One finding per qualifying comparison; empty when none qualifies.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $this->assignments = $this->collectAssignments($analysisUnit);
        $this->functions   = [];
        foreach (NodeIndex::nodesOf($analysisUnit, Stmt\Function_::class) as $function) {
            $this->functions[($function->namespacedName ?? $function->name)->toLowerString()] ??= $function;
        }

        $findings = [];
        $operators         = [
            Expr\BinaryOp\Equal::class        => '==',
            Expr\BinaryOp\Identical::class    => '===',
            Expr\BinaryOp\NotEqual::class     => '!=',
            Expr\BinaryOp\NotIdentical::class => '!==',
        ];
        foreach (NodeIndex::nodesOfAny($analysisUnit, [...array_keys($operators), Expr\FuncCall::class]) as $node) {
            $sides = $this->comparedSides($node);
            $kind  = $sides === null ? self::NO_DIGEST : $this->qualifyingKind($sides[0], $sides[1]);
            if ($kind !== self::NO_DIGEST) {
                $operator   = $operators[$node::class] ?? ($node instanceof Expr\FuncCall ? (string) $this->callName($node) : '');
                $findings[] = $this->finding($analysisUnit, $node, $operator, $kind);
            }
        }

        $this->assignments = [];
        $this->functions   = [];

        return $findings;
    }

    /**
     * Returns the two compared values of an equality operator or a strcmp()-style call.
     *
     * @param Node $node - Candidate comparison.
     *
     * @return array{0: Expr, 1: Expr}|null - Left and right values; null for any other node or a call missing an argument.
     */
    private function comparedSides(Node $node): ?array
    {
        if ($node instanceof Expr\BinaryOp) {
            return [$node->left, $node->right];
        }

        if (!$node instanceof Expr\FuncCall) {
            return null;
        }

        $name = $this->callName($node);
        if (!in_array($name, self::COMPARE_FUNCTIONS, true)) {
            return null;
        }

        $left  = SecurityNodeHelper::sinkArgumentValue($node, 0, $name);
        $right = SecurityNodeHelper::sinkArgumentValue($node, 1, $name);

        return $left === null || $right === null ? null : [$left, $right];
    }

    /**
     * Returns the digest kind that makes a comparison reportable.
     *
     * A side counts only when the other side is not a constant. An HMAC side always qualifies; a plain-hash side qualifies only
     * when a name on either side carries a secret word.
     *
     * @param Expr $left - Left compared value.
     * @param Expr $right - Right compared value.
     *
     * @return int - MAC_DIGEST or HASH_DIGEST for a reportable comparison; NO_DIGEST otherwise.
     */
    private function qualifyingKind(Expr $left, Expr $right): int
    {
        $leftKind  = $this->isConstant($right) ? self::NO_DIGEST : $this->digestKind($left, 0);
        $rightKind = $this->isConstant($left) ? self::NO_DIGEST : $this->digestKind($right, 0);
        $kind      = max($leftKind, $rightKind);
        if ($kind !== self::HASH_DIGEST) {
            return $kind;
        }

        return $this->carriesSecretWord($left) || $this->carriesSecretWord($right) ? self::HASH_DIGEST : self::NO_DIGEST;
    }

    /**
     * Returns how strongly an expression is shown to be a digest.
     *
     * @param Expr $expr - Compared value, assigned value or returned value.
     * @param int  $depth - Locals and helpers already followed.
     *
     * @return int - MAC_DIGEST, HASH_DIGEST or NO_DIGEST.
     */
    private function digestKind(Expr $expr, int $depth): int
    {
        if ($depth > self::MAX_RESOLUTION_DEPTH) {
            return self::NO_DIGEST;
        }

        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->localKind($expr, $expr->name, $depth);
        }

        if ($expr instanceof Expr\FuncCall) {
            return $this->functionCallKind($expr, $depth);
        }

        if ($expr instanceof Expr\MethodCall || $expr instanceof Expr\StaticCall) {
            $method = $this->sameClassMethod($expr);

            return $method === null ? self::NO_DIGEST : $this->returnedKind($method, $depth + 1);
        }

        return self::NO_DIGEST;
    }

    /**
     * Returns the strongest digest kind any plain assignment in the local's scope gives it, in any order.
     *
     * @param Expr\Variable $variable - Local read in a comparison or a return.
     * @param string        $name - The local's name.
     * @param int           $depth - Locals and helpers already followed.
     *
     * @return int - The strongest kind among the local's assigned values; NO_DIGEST when none is a digest.
     */
    private function localKind(Expr\Variable $variable, string $name, int $depth): int
    {
        $scope = $this->scopeId(SecurityNodeHelper::enclosingFunctionLike($variable));
        $kind  = self::NO_DIGEST;
        foreach ($this->assignments[$scope][$name] ?? [] as $assigned) {
            $kind = max($kind, $this->digestKind($assigned, $depth + 1));
        }

        return $kind;
    }

    /**
     * Returns the digest kind of a function call: a MAC or hash function, an encoder around one, or a function the file declares.
     *
     * @param Expr\FuncCall $call - Function call.
     * @param int           $depth - Locals and helpers already followed.
     *
     * @return int - The call's digest kind; NO_DIGEST for any other function.
     */
    private function functionCallKind(Expr\FuncCall $call, int $depth): int
    {
        $name = $this->callName($call);
        if (in_array($name, self::MAC_FUNCTIONS, true)) {
            return self::MAC_DIGEST;
        }

        if (in_array($name, self::HASH_FUNCTIONS, true)) {
            $algorithm = $name === 'hash' ? SecurityNodeHelper::argumentValue($call->args, 0, ['algo']) : null;
            $isChecksum = $algorithm instanceof Scalar\String_ && in_array(strtolower($algorithm->value), self::CHECKSUM_ALGORITHMS, true);

            return $isChecksum ? self::NO_DIGEST : self::HASH_DIGEST;
        }

        $encoded = in_array($name, self::DIGEST_ENCODERS, true) ? SecurityNodeHelper::argumentValue($call->args, 0) : null;
        if ($encoded !== null) {
            return $this->digestKind($encoded, $depth);
        }

        $declared = $name === null ? null : ($this->functions[$name] ?? null);

        return $declared === null ? self::NO_DIGEST : $this->returnedKind($declared, $depth + 1);
    }

    /**
     * Resolves a direct call, preferring a visible namespace declaration over PHP's global fallback.
     * @param Expr\FuncCall $call - Candidate comparison or digest producer.
     * @return string|null - Lowercase name of the called function, or null for an indirect call.
     */
    private function callName(Expr\FuncCall $call): ?string
    {
        $resolved = SecurityNodeHelper::resolvedFunctionName($call);
        if ($resolved !== null || !$call->name instanceof Node\Name || $call->isFirstClassCallable()) {
            return $resolved;
        }

        $fallback = $call->name->getAttribute('namespacedName');
        if (!$fallback instanceof Node\Name) {
            return null;
        }

        $local = $fallback->toLowerString();

        return isset($this->functions[$local]) ? $local : $call->name->toLowerString();
    }

    /**
     * Returns the strongest digest kind among a function's own return statements, judged with its own locals.
     *
     * @param FunctionLike $function - Helper function or method the file declares.
     * @param int          $depth - Locals and helpers already followed.
     *
     * @return int - The strongest returned kind; NO_DIGEST when no return yields a digest.
     */
    private function returnedKind(FunctionLike $function, int $depth): int
    {
        $kind = self::NO_DIGEST;
        foreach ((new NodeFinder())->findInstanceOf($function->getStmts() ?? [], Stmt\Return_::class) as $return) {
            // A return inside a closure belongs to the closure, not to this helper.
            if ($return->expr !== null && SecurityNodeHelper::enclosingFunctionLike($return) === $function) {
                $kind = max($kind, $this->digestKind($return->expr, $depth));
            }
        }

        return $kind;
    }

    /**
     * Finds the method `$this->name()`, `self::name()` or `static::name()` calls in the enclosing class.
     *
     * @param Expr\MethodCall|Expr\StaticCall $call - Method or static call.
     *
     * @return Stmt\ClassMethod|null - The declared method; null for another receiver, a dynamic name or a method the class lacks.
     */
    private function sameClassMethod(Expr\MethodCall|Expr\StaticCall $call): ?Stmt\ClassMethod
    {
        $isOwnReceiver = $call instanceof Expr\MethodCall
            ? $call->var instanceof Expr\Variable && $call->var->name === 'this'
            : $call->class instanceof Node\Name && in_array($call->class->toLowerString(), ['self', 'static'], true);
        $method = SecurityNodeHelper::methodName($call);
        $class  = $call->getAttribute('parent');
        while ($class instanceof Node && !$class instanceof Stmt\ClassLike) {
            $class = $class->getAttribute('parent');
        }

        return $isOwnReceiver && $method !== null && $class instanceof Stmt\ClassLike ? $class->getMethod($method) : null;
    }

    /**
     * Reports whether a value is a constant that cannot carry an attacker's guess.
     *
     * @param Expr $expr - Compared value.
     *
     * @return bool - True for a scalar literal, a constant or class constant, or an empty array.
     */
    private function isConstant(Expr $expr): bool
    {
        return $expr instanceof Scalar\String_ || $expr instanceof Scalar\Int_ || $expr instanceof Scalar\Float_
            || $expr instanceof Expr\ConstFetch || $expr instanceof Expr\ClassConstFetch
            || ($expr instanceof Expr\Array_ && $expr->items === []);
    }

    /**
     * Reports whether any name inside a compared value carries a secret word.
     *
     * Names are variables, properties, string array keys and called functions or methods, split at case changes and at characters
     * other than letters and digits.
     *
     * @param Expr $expr - Compared value.
     *
     * @return bool - True when one word of one name is a secret word.
     */
    private function carriesSecretWord(Expr $expr): bool
    {
        foreach ((new NodeFinder())->find($expr, static fn(Node $node): bool => true) as $node) {
            $name = match (true) {
                $node instanceof Expr\Variable && is_string($node->name)                                 => $node->name,
                $node instanceof Node\Identifier                                                         => $node->toString(),
                $node instanceof Expr\ArrayDimFetch && $node->dim instanceof Scalar\String_               => $node->dim->value,
                $node instanceof Expr\FuncCall && $node->name instanceof Node\Name                        => $node->name->getLast(),
                default                                                                                   => '',
            };
            $words = preg_split('/[^A-Za-z0-9]+|(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', $name, -1, PREG_SPLIT_NO_EMPTY);
            if (array_intersect(array_map(strtolower(...), $words === false ? [] : $words), self::SECRET_WORDS) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Groups the file's plain assignments to named locals by the function, closure or file scope they run in.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file.
     *
     * @return array<int, array<string, list<Expr>>> - Assigned values keyed by scope id, then local name.
     */
    private function collectAssignments(AnalysisUnit $analysisUnit): array
    {
        $assignments = [];
        foreach (NodeIndex::nodesOf($analysisUnit, Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Expr\Variable && is_string($assign->var->name)) {
                $scope = $this->scopeId(SecurityNodeHelper::enclosingFunctionLike($assign));
                $assignments[$scope][$assign->var->name][] = $assign->expr;
            }
        }

        return $assignments;
    }

    /**
     * Returns a stable id for a scope within one analysis.
     *
     * @param FunctionLike|null $function - Enclosing function, method or closure; null for file-level code.
     *
     * @return int - The function's object id, or 0 for file-level code.
     */
    private function scopeId(?FunctionLike $function): int
    {
        return $function === null ? 0 : spl_object_id($function);
    }

    /**
     * Builds the timing-safe-comparison finding.
     *
     * @param AnalysisUnit $analysisUnit - Unit being scanned; supplies the display path.
     * @param Node         $comparison - Comparison whose line anchors the finding.
     * @param string       $operator - Operator or function that compares, shown in the metadata.
     * @param int          $kind - MAC_DIGEST or HASH_DIGEST.
     *
     * @return Finding - Warning-level, medium-confidence security finding with the comparison and digest kind in its metadata.
     */
    private function finding(AnalysisUnit $analysisUnit, Node $comparison, string $operator, int $kind): Finding
    {
        return new Finding(
            ruleId:      self::ID,
            message:     sprintf('Computed %s compared with %s, which does not take constant time.', $kind === self::MAC_DIGEST ? 'HMAC' : 'hash', $operator),
            filePath:    $analysisUnit->file->displayPath,
            line:        $comparison->getStartLine(),
            severity:    Severity::Warning,
            pillar:      Pillar::Security,
            tier:        RuleTier::V01,
            confidence:  Confidence::Medium,
            remediation: 'Compare MACs, signatures and token digests with hash_equals() when available. '
                         . 'Otherwise, use a maintained constant-time comparison implementation.',
            metadata:    ['comparison' => $operator, 'digest' => $kind === self::MAC_DIGEST ? 'hmac' : 'hash'],
        );
    }
}

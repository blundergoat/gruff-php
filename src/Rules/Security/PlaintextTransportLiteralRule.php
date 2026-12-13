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
use PhpParser\Node\Scalar;
use PhpParser\PrettyPrinter\Standard;

/**
 * Flags a remote http:// URL configured or used by cURL, a PHP stream read or a recognised HTTP client.
 *
 * Plain HTTP lacks transport encryption. The rule looks for a host it can resolve from source and skips recognised local and metadata hosts.
 * Runs per file at warning severity and medium confidence because it cannot see the actual network path or its protections.
 */
final class PlaintextTransportLiteralRule implements RuleInterface
{
    /**
     * Stable rule identifier for plaintext transport findings.
     */
    public const ID = 'security.plaintext-transport-literal';

    /**
     * PHP stream functions that fetch their first argument when it carries a URL scheme.
     *
     * @var list<string> - Lower-case global function names.
     */
    private const STREAM_FUNCTIONS = ['file', 'file_get_contents', 'fopen', 'get_headers', 'readfile'];

    /**
     * HTTP client methods that take the URL first, except request(), which takes it second; an Async suffix is dropped first.
     *
     * @var list<string> - Lower-case method names.
     */
    private const CLIENT_METHODS = ['delete', 'get', 'head', 'options', 'patch', 'post', 'put', 'request'];

    /**
     * Client classes whose instances, parameters and properties send requests through the client methods.
     *
     * @var list<string> - Fully-qualified class and interface names.
     */
    private const CLIENT_TYPES = [
        'GuzzleHttp\\Client',
        'GuzzleHttp\\ClientInterface',
        'Symfony\\Component\\HttpClient\\CurlHttpClient',
        'Symfony\\Component\\HttpClient\\NativeHttpClient',
        'Symfony\\Contracts\\HttpClient\\HttpClientInterface',
    ];

    /**
     * Static entry points whose result, or any call chained on it, is an HTTP client.
     *
     * @var list<string> - Fully-qualified class names: Laravel's Http facade and Symfony's HttpClient factory.
     */
    private const CLIENT_FACTORIES = ['Illuminate\\Support\\Facades\\Http', 'Symfony\\Component\\HttpClient\\HttpClient'];

    /**
     * Host names that resolve to the machine itself or to a cloud metadata service on the local link.
     *
     * @var list<string> - Lower-case host names.
     */
    private const LOCAL_HOST_NAMES = ['localhost', 'metadata', 'metadata.google.internal'];

    /**
     * How many named values, such as a local holding a class constant, the URL resolution follows.
     */
    private const MAX_RESOLUTION_DEPTH = 3;

    /**
     * Describes the plaintext-transport rule for the registry and reports.
     *
     * @return RuleDefinition - Warning-level, medium-confidence security metadata, on by default, with its false-positive shapes.
     */
    public function definition(): RuleDefinition
    {
        // Medium confidence: a written-out remote http:// host is real plaintext traffic unless a proxy or private link protects it.
        return new RuleDefinition(
            id:              self::ID,
            name:            'Plaintext HTTP endpoint',
            pillar:          Pillar::Security,
            tier:            RuleTier::V01,
            defaultSeverity: Severity::Warning,
            confidence:      Confidence::Medium,
            description:     'Flags an http:// URL naming a remote host that reaches curl_init(), CURLOPT_URL, a stream read such as '
                             . 'file_get_contents(), or a Guzzle, Symfony or Laravel HTTP client. Loopback, link-local and cloud metadata hosts stay quiet.',
            falsePositiveShapes: [
                [
                    'shape'      => 'An http:// address on a private network the project controls, such as a service name inside a container network.',
                    'mitigation' => 'The rule cannot see the network path, so confirm the link is private and trusted, then suppress the finding with a reason.',
                ],
            ],
        );
    }

    /**
     * Reports each modelled network call whose URL argument names a remote host over plain http://.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file whose calls and constructors are checked.
     * @param RuleContext  $ruleContext - Unused; the rule interface requires it, and this rule reads no options or project root.
     *
     * @return list<Finding> - One finding per call whose URL resolves to a remote http:// host; empty when none does.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $findings = [];
        $assignments = null;
        foreach (NodeIndex::nodesOfAny($analysisUnit, [Expr\FuncCall::class, Expr\MethodCall::class, Expr\StaticCall::class, Expr\New_::class]) as $call) {
            [$url, $sink] = $this->urlArgument($call);
            if ($url === null || ($url instanceof Scalar\String_ && strncasecmp($url->value, 'http://', 7) !== 0)) {
                continue;
            }

            // A method name such as get() is generic. Require a recognised HTTP client before treating it as a request.
            if (($call instanceof Expr\MethodCall || $call instanceof Expr\StaticCall)
                && !$this->isClientCall($call, $assignments ??= self::indexClientAssignments($analysisUnit))) {
                continue;
            }

            $host = $this->remoteHost($analysisUnit, $url, 0);
            if ($host !== null) {
                $findings[] = $this->finding($analysisUnit, $call, $sink, $host);
            }
        }

        return $findings;
    }

    /**
     * Picks the URL argument of a modelled network call.
     *
     * @param Node $call - Function, method, static or constructor call from the file.
     *
     * @return array{0: Expr|null, 1: string} - The URL argument and the sink name; a null URL when the call is not modelled.
     */
    private function urlArgument(Node $call): array
    {
        if ($call instanceof Expr\FuncCall) {
            return $this->functionUrlArgument($call);
        }

        if ($call instanceof Expr\New_) {
            return $this->constructorUrlArgument($call);
        }

        if (!$call instanceof Expr\MethodCall && !$call instanceof Expr\StaticCall) {
            return [null, ''];
        }

        $method = SecurityNodeHelper::methodName($call);
        $method = $method === null ? null : (str_ends_with($method, 'async') ? substr($method, 0, -5) : $method);
        if ($method === null || !in_array($method, self::CLIENT_METHODS, true)) {
            return [null, ''];
        }

        // The URL is the first argument, except for request($method, $url).
        return [SecurityNodeHelper::argumentValue($call->args, $method === 'request' ? 1 : 0), $method];
    }

    /**
     * Picks the URL argument of a cURL setup call or a stream read.
     *
     * @param Expr\FuncCall $call - Global function call.
     *
     * @return array{0: Expr|null, 1: string} - The URL argument and the function name; a null URL for any other function.
     */
    private function functionUrlArgument(Expr\FuncCall $call): array
    {
        $name = SecurityNodeHelper::resolvedFunctionName($call) ?? SecurityNodeHelper::globalFunctionName($call);
        if ($name === 'curl_init' || in_array($name, self::STREAM_FUNCTIONS, true)) {
            return [SecurityNodeHelper::sinkArgumentValue($call, 0, $name), $name];
        }

        $option = SecurityNodeHelper::sinkArgumentValue($call, 1, $name);
        if ($name === 'curl_setopt' && $option instanceof Expr && SecurityNodeHelper::constantName($option) === 'CURLOPT_URL') {
            return [SecurityNodeHelper::sinkArgumentValue($call, 2, $name), $name];
        }

        if ($name === 'curl_setopt_array' && $option instanceof Expr\Array_) {
            return [$this->arrayValue($option, static fn(Node $key): bool => SecurityNodeHelper::constantName($key) === 'CURLOPT_URL'), $name];
        }

        return [null, ''];
    }

    /**
     * Picks the URL a constructor sends to: a Guzzle client's base_uri option, a PSR-7 request's URI or a SOAP client's WSDL.
     *
     * @param Expr\New_ $new - Constructor call.
     *
     * @return array{0: Expr|null, 1: string} - The URL argument and the class shown as the sink; a null URL for any other class.
     */
    private function constructorUrlArgument(Expr\New_ $new): array
    {
        if (SecurityNodeHelper::hasMatchingClassName($new->class, ['GuzzleHttp\\Client'])) {
            $options = SecurityNodeHelper::argumentValue($new->args, 0);
            $isBaseUri = static fn(Node $key): bool => $key instanceof Scalar\String_ && $key->value === 'base_uri';

            return [$options instanceof Expr\Array_ ? $this->arrayValue($options, $isBaseUri) : null, 'GuzzleHttp\\Client'];
        }

        if (SecurityNodeHelper::hasMatchingClassName($new->class, ['GuzzleHttp\\Psr7\\Request'])) {
            return [SecurityNodeHelper::argumentValue($new->args, 1), 'GuzzleHttp\\Psr7\\Request'];
        }

        // SoapClient fetches its WSDL from the first argument, and by default sends calls to the endpoint that WSDL names.
        if (SecurityNodeHelper::hasMatchingClassName($new->class, ['\\SoapClient'])) {
            return [SecurityNodeHelper::argumentValue($new->args, 0), 'SoapClient'];
        }

        return [null, ''];
    }

    /**
     * Returns the last statically known value of a keyed option.
     *
     * @param Expr\Array_          $array - Literal array of options.
     * @param callable(Node): bool $isKey - Whether an entry's key is the wanted one.
     *
     * @return Expr|null - The matching value if later entries cannot replace it.
     */
    private function arrayValue(Expr\Array_ $array, callable $isKey): ?Expr
    {
        foreach (array_reverse($array->items) as $item) {
            $key = $item->key;
            if ($key !== null && $isKey($key)) {
                return $item->value;
            }

            // An unpack or unknown key after the match may replace the value.
            if ($item->unpack || ($key !== null && !$key instanceof Scalar\String_
                && !$key instanceof Scalar\Int_ && !$key instanceof Expr\ConstFetch)) {
                return null;
            }
        }

        return null;
    }

    /**
     * Reports whether a method or static call is made on an HTTP client.
     *
     * A client is a known client class built with `new`, a factory or facade call or a chain started by one, a parameter or
     * property typed with a client type, or a local that only ever holds one of those.
     *
     * @param Expr\MethodCall|Expr\StaticCall $call - Call whose receiver is checked.
     * @param array<string, list<Expr>> $assignments - Client local assignments by scope and name.
     *
     * @return bool - True when the receiver is shown to be an HTTP client; false for any receiver the rule cannot place.
     */
    private function isClientCall(Expr\MethodCall|Expr\StaticCall $call, array $assignments): bool
    {
        if ($call instanceof Expr\StaticCall) {
            return SecurityNodeHelper::hasMatchingClassName($call->class, ['Illuminate\\Support\\Facades\\Http']);
        }

        return $this->isClientValue($call->var, $assignments);
    }

    /**
     * Reports whether an expression evaluates to an HTTP client.
     *
     * @param Expr               $receiver - Receiver, or a value assigned to a receiver local.
     * @param array<string, list<Expr>> $assignments - Client local assignments by scope and name.
     * @param array<string, true> $resolving - Locals whose assignments are already being read, keyed by function and name.
     *
     * @return bool - True for a client construction, factory or facade chain, typed parameter or property, or a local holding one.
     */
    private function isClientValue(Expr $receiver, array $assignments, array $resolving = []): bool
    {
        // A chain such as Http::withToken($token)->timeout(5) stays a client while it starts at a client factory.
        $root = $receiver;
        while ($root instanceof Expr\MethodCall) {
            $root = $root->var;
        }

        if ($root instanceof Expr\StaticCall) {
            return SecurityNodeHelper::hasMatchingClassName($root->class, self::CLIENT_FACTORIES);
        }

        if ($root !== $receiver) {
            return false;
        }

        if ($receiver instanceof Expr\New_) {
            return SecurityNodeHelper::hasMatchingClassName($receiver->class, self::CLIENT_TYPES);
        }

        if ($receiver instanceof Expr\PropertyFetch) {
            return $this->isClientProperty($receiver);
        }

        return $receiver instanceof Expr\Variable && $this->isClientLocal($receiver, $assignments, $resolving);
    }

    /**
     * Reports whether a variable inside a function is a client-typed parameter, or a local that only ever holds a client.
     *
     * @param Expr\Variable       $variable - Receiver variable.
     * @param array<string, list<Expr>> $assignments - Client local assignments by scope and name.
     * @param array<string, true> $resolving - Locals whose assignments are already being read, keyed by function and name.
     *
     * @return bool - True when its parameter type or every assignment shows a client; false otherwise, including any file-level variable
     *                and a local reached again through its own assignments.
     */
    private function isClientLocal(Expr\Variable $variable, array $assignments, array $resolving): bool
    {
        $function = SecurityNodeHelper::enclosingFunctionLike($variable);
        if ($function === null || !is_string($variable->name)) {
            return false;
        }

        foreach ($function->getParams() as $param) {
            if ($param->var instanceof Expr\Variable && $param->var->name === $variable->name) {
                return $this->isClientType($param->type);
            }
        }

        $key = spl_object_id($function) . ':' . $variable->name;
        // Locals that copy each other, such as `$next = $current; $current = $next;`, would otherwise be read forever.
        if (isset($resolving[$key])) {
            return false;
        }

        return $this->onlyHoldsClients($assignments[$key] ?? [], $assignments, [...$resolving, $key => true]);
    }

    /**
     * Reports whether every plain assignment to a local in its function is a client, with at least one.
     *
     * @param list<Expr> $values - Values assigned to the candidate receiver.
     * @param array<string, list<Expr>> $assignments - Client local assignments by scope and name.
     * @param array<string, true> $resolving - Locals whose assignments are already being read, this one included.
     *
     * @return bool - True when one or more assignments exist and each is a client value; false otherwise.
     */
    private function onlyHoldsClients(array $values, array $assignments, array $resolving): bool
    {
        foreach ($values as $value) {
            if (!$this->isClientValue($value, $assignments, $resolving)) {
                return false;
            }
        }

        return $values !== [];
    }

    /**
     * Indexes receiver assignments once, keeping same-named locals in different scopes separate.
     * @param AnalysisUnit $analysisUnit - Parsed file containing candidate receivers.
     * @return array<string, list<Expr>> - Assigned values by function object ID and local name.
     */
    private static function indexClientAssignments(AnalysisUnit $analysisUnit): array
    {
        $assignments = [];
        foreach (NodeIndex::nodesOf($analysisUnit, Expr\Assign::class) as $assignment) {
            $variable = $assignment->var;
            $scope = SecurityNodeHelper::enclosingFunctionLike($assignment);
            if ($variable instanceof Expr\Variable && is_string($variable->name) && $scope !== null) {
                $assignments[spl_object_id($scope) . ':' . $variable->name][] = $assignment->expr;
            }
        }

        return $assignments;
    }

    /**
     * Reports whether `$this->name` is declared, or constructor-promoted, with a client type in the enclosing class.
     *
     * @param Expr\PropertyFetch $fetch - Property read used as a receiver.
     *
     * @return bool - True when the property's declared type is a client type; false for other receivers or untyped properties.
     */
    private function isClientProperty(Expr\PropertyFetch $fetch): bool
    {
        if (!$fetch->var instanceof Expr\Variable || $fetch->var->name !== 'this' || !$fetch->name instanceof Node\Identifier) {
            return false;
        }

        $class = $this->enclosingClass($fetch);
        if ($class === null) {
            return false;
        }

        $name = $fetch->name->toString();
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $item) {
                if ($item->name->toString() === $name) {
                    return $this->isClientType($property->type);
                }
            }
        }

        $constructor = $class->getMethod('__construct');
        foreach ($constructor === null ? [] : $constructor->params as $param) {
            if ($param->flags !== 0 && $param->var instanceof Expr\Variable && $param->var->name === $name) {
                return $this->isClientType($param->type);
            }
        }

        return false;
    }

    /**
     * Reports whether a declared type is one of the client types, allowing a nullable form.
     *
     * @param Node|null $type - Parameter or property type node.
     *
     * @return bool - True for a client class or interface name; false for no type, a union or any other name.
     */
    private function isClientType(?Node $type): bool
    {
        $type = $type instanceof Node\NullableType ? $type->type : $type;

        return $type instanceof Node\Name && SecurityNodeHelper::hasMatchingClassName($type, self::CLIENT_TYPES);
    }

    /**
     * Returns the class-like declaration around a node.
     *
     * @param Node $node - Node inside a class body.
     *
     * @return Node\Stmt\ClassLike|null - Nearest enclosing class, trait or enum; null at file scope.
     */
    private function enclosingClass(Node $node): ?Node\Stmt\ClassLike
    {
        $current = $node->getAttribute('parent');
        while ($current instanceof Node && !$current instanceof Node\Stmt\ClassLike) {
            $current = $current->getAttribute('parent');
        }

        return $current instanceof Node\Stmt\ClassLike ? $current : null;
    }

    /**
     * Returns the remote host of a URL expression sent over plain http://.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file, searched for the constants and locals the URL names.
     * @param Expr         $url - URL argument or a value it names.
     * @param int          $depth - Named values already followed to reach this expression.
     *
     * @return string|null - Lower-case host; null when the URL is not http://, its host is not written out, or the host is local.
     */
    private function remoteHost(AnalysisUnit $analysisUnit, Expr $url, int $depth): ?string
    {
        $leading = $this->leadingText($analysisUnit, $url, $depth);
        if ($leading === null) {
            return null;
        }

        $host = $this->httpHost($leading[0], $leading[1]);

        return $host === null || $this->isLocalOnlyHost($host) ? null : $host;
    }

    /**
     * Returns the literal text a URL expression starts with, following the left side of `.`, interpolation, sprintf() formats and names.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file, searched for named values.
     * @param Expr         $url - URL expression.
     * @param int          $depth - Named values already followed.
     *
     * @return array{0: string, 1: bool}|null - The text and whether the value ends where the text ends; null when the start is not literal.
     */
    private function leadingText(AnalysisUnit $analysisUnit, Expr $url, int $depth): ?array
    {
        if ($url instanceof Scalar\String_) {
            return [$url->value, true];
        }

        if ($url instanceof Expr\BinaryOp\Concat) {
            $left = $this->leadingText($analysisUnit, $url->left, $depth);
            if ($left === null || !$left[1]) {
                return $left;
            }

            // The right side can complete or extend the host while the left side is fully known.
            $right = $this->leadingText($analysisUnit, $url->right, $depth);

            return [$left[0] . ($right[0] ?? ''), $right[1] ?? false];
        }

        if ($url instanceof Scalar\InterpolatedString) {
            $first = $url->parts[0] ?? null;

            return $first instanceof Node\InterpolatedStringPart ? [$first->value, count($url->parts) === 1] : null;
        }

        if ($url instanceof Expr\FuncCall && SecurityNodeHelper::globalFunctionName($url) === 'sprintf') {
            $format = SecurityNodeHelper::argumentValue($url->args, 0);

            return $format instanceof Scalar\String_ ? [$format->value, false] : null;
        }

        $named = $depth < self::MAX_RESOLUTION_DEPTH ? $this->namedValue($analysisUnit, $url) : null;

        return $named === null ? null : $this->leadingText($analysisUnit, $named, $depth + 1);
    }

    /**
     * Resolves a named value to the single expression it holds.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file searched for the declaration.
     * @param Expr         $expr - Local, class constant or constant.
     *
     * @return Expr|null - The held value; null when the name has no single value the rule can see.
     */
    private function namedValue(AnalysisUnit $analysisUnit, Expr $expr): ?Expr
    {
        if ($expr instanceof Expr\Variable) {
            return $this->localValue($analysisUnit, $expr);
        }

        if ($expr instanceof Expr\ClassConstFetch) {
            return $this->classConstantValue($expr);
        }

        return $expr instanceof Expr\ConstFetch ? $this->fileConstantValue($analysisUnit, $expr->name) : null;
    }

    /**
     * Returns the value of a local whose every write assigns the same expression text, written before the use.
     *
     * @param AnalysisUnit  $analysisUnit - Parsed file searched for the local's writes.
     * @param Expr\Variable $variable - Local read as a URL.
     *
     * @return Expr|null - The first assigned value when every write is a plain assignment that prints identically; null otherwise.
     */
    private function localValue(AnalysisUnit $analysisUnit, Expr\Variable $variable): ?Expr
    {
        $first    = null;
        $printer  = new Standard();
        $isProven = LocalAssignmentEvidence::onlyEverHolds(
            $analysisUnit,
            $variable,
            static function (Expr $assigned) use (&$first, $printer): bool {
                $first ??= $assigned;

                // Every write must hold the same URL text, so the host the rule reports is the one the call can receive.
                return $printer->prettyPrintExpr($first) === $printer->prettyPrintExpr($assigned);
            },
            true,
        );

        return $isProven ? $first : null;
    }

    /**
     * Returns the value of `self::NAME`, `static::NAME` or `Name::NAME` when the enclosing class declares that constant.
     *
     * @param Expr\ClassConstFetch $fetch - Class constant read.
     *
     * @return Expr|null - The constant's value; null for another class or an undeclared constant.
     */
    private function classConstantValue(Expr\ClassConstFetch $fetch): ?Expr
    {
        $class = $this->enclosingClass($fetch);
        if ($class === null || !$fetch->name instanceof Node\Identifier || !$fetch->class instanceof Node\Name) {
            return null;
        }

        $owner = strtolower($fetch->class->toString());
        $isOwnClass = in_array($owner, ['self', 'static'], true) || ($class->name !== null && $owner === strtolower($class->name->toString()));
        foreach ($isOwnClass ? $class->getConstants() : [] as $constants) {
            foreach ($constants->consts as $constant) {
                if ($constant->name->toString() === $fetch->name->toString()) {
                    return $constant->value;
                }
            }
        }

        return null;
    }

    /**
     * Returns the value of a constant the file declares once, with `const` or a two-argument `define()`.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file searched for declarations.
     * @param Node\Name    $name - Constant reference with its resolved name or namespace fallback.
     *
     * @return Expr|null - The declared value; null when the file declares the name never or more than once.
     */
    private function fileConstantValue(AnalysisUnit $analysisUnit, Node\Name $name): ?Expr
    {
        $resolved = $name->getAttribute('resolvedName');
        $local = $name->getAttribute('namespacedName');
        $global = $resolved instanceof Node\Name ? $resolved->toString() : $name->toString();
        $preferred = $local instanceof Node\Name ? $local->toString() : $global;
        $values = [];
        foreach (NodeIndex::nodesOf($analysisUnit, Node\Const_::class) as $constant) {
            if ($constant->getAttribute('parent') instanceof Node\Stmt\Const_) {
                $declared = ($constant->namespacedName ?? $constant->name)->toString();
                if ($declared === $preferred || $declared === $global) {
                    $values[$declared][] = $constant->value;
                }
            }
        }

        foreach (NodeIndex::nodesOf($analysisUnit, Expr\FuncCall::class) as $call) {
            $function = SecurityNodeHelper::resolvedFunctionName($call) ?? SecurityNodeHelper::globalFunctionName($call);
            $constantName = $function === 'define' ? SecurityNodeHelper::argumentValue($call->args, 0, ['constant_name']) : null;
            if ($constantName instanceof Scalar\String_ && ($constantName->value === $preferred || $constantName->value === $global)) {
                $definedValue = SecurityNodeHelper::argumentValue($call->args, 1, ['value']);
                if ($definedValue !== null) {
                    $values[$constantName->value][] = $definedValue;
                }
            }
        }

        $matches = $values[$preferred] ?? $values[$global] ?? [];

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * Returns the host written in http:// URL text, without user information or port.
     *
     * @param string $text - Literal text the URL starts with.
     * @param bool   $isWhole - Whether the URL ends where the text ends, so an unterminated host is still complete.
     *
     * @return string|null - Lower-case host; null for another scheme, a host the text leaves open, or a template or format placeholder.
     */
    private function httpHost(string $text, bool $isWhole): ?string
    {
        if (strncasecmp($text, 'http://', 7) !== 0) {
            return null;
        }

        $rest      = substr($text, 7);
        $end       = strcspn($rest, '/?#');
        $authority = substr($rest, 0, $end);
        $hostPort  = substr($authority, (int) strrpos('@' . $authority, '@'));
        // Text such as 'http://api.' . $domain leaves the host open; a port separator or a path closes it.
        if ($end === strlen($rest) && !$isWhole && !str_contains(ltrim($hostPort, '['), ':')) {
            return null;
        }

        if (str_starts_with($hostPort, '[')) {
            $closing = strpos($hostPort, ']');
            $host    = $closing === false ? '' : substr($hostPort, 1, $closing - 1);
        } else {
            $colon = strrpos($hostPort, ':');
            $host  = $colon === false ? $hostPort : substr($hostPort, 0, $colon);
        }

        $host = rtrim($host, '.');

        return $host === '' || strpbrk($host, "%{}\$<> \t") !== false ? null : strtolower($host);
    }

    /**
     * Reports whether a request to a host stays on the machine or its local link.
     *
     * @param string $host - Lower-case host without port or brackets.
     *
     * @return bool - True for localhost and .localhost names, the cloud metadata names, a loopback, unspecified or link-local address.
     */
    private function isLocalOnlyHost(string $host): bool
    {
        if (in_array($host, self::LOCAL_HOST_NAMES, true) || str_ends_with($host, '.localhost')) {
            return true;
        }

        $packed = filter_var($host, FILTER_VALIDATE_IP) === false ? false : inet_pton($host);
        if ($packed === false) {
            // Only a real address is matched by range, so a name such as 127.example.com stays remote.
            return false;
        }

        if (strlen($packed) === 4) {
            return $packed[0] === "\x7f" || $packed === "\0\0\0\0" || str_starts_with($packed, "\xa9\xfe");
        }

        return $packed === str_repeat("\0", 15) . "\x01" || $packed === str_repeat("\0", 16)
            || ($packed[0] === "\xfe" && (ord($packed[1]) & 0xc0) === 0x80);
    }

    /**
     * Builds the plaintext-transport finding.
     *
     * @param AnalysisUnit $analysisUnit - Unit being scanned; supplies the display path.
     * @param Node         $call - Network call whose line anchors the finding.
     * @param string       $sink - Function, method or class that sends the request.
     * @param string       $host - Remote host the URL names.
     *
     * @return Finding - Warning-level, medium-confidence security finding with the sink and host in its metadata.
     */
    private function finding(AnalysisUnit $analysisUnit, Node $call, string $sink, string $host): Finding
    {
        return new Finding(
            ruleId:      self::ID,
            message:     sprintf('Plaintext http:// request to remote host %s through %s.', $host, $sink),
            filePath:    $analysisUnit->file->displayPath,
            line:        $call->getStartLine(),
            severity:    Severity::Warning,
            pillar:      Pillar::Security,
            tier:        RuleTier::V01,
            confidence:  Confidence::Medium,
            remediation: 'Use https:// for remote endpoints; keep http:// for loopback and metadata addresses, or for a network path you have confirmed is private and trusted.',
            metadata:    ['host' => $host, 'sink' => $sink],
        );
    }
}

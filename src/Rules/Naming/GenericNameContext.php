<?php

declare(strict_types=1);

namespace GruffPhp\Rules\Naming;

use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;

/**
 * Tells when the code around a generic word already says what it stands for, so a longer name would only repeat it.
 * `$value` is clear in `setHeader($name, $value)`, in `$header->value` and in `foreach ($headers as $name => $value)`.
 * `$data` in `process($type, $data)` is not.
 */
final class GenericNameContext
{
    /**
     * The one generic word that names a role: a value always belongs to something, so it is clear beside its owner.
     */
    private const VALUE = 'value';

    /**
     * Reports whether a parameter's name is explained by its neighbours, its type, its callable or an inherited signature.
     *
     * @param Param                    $parameter      - Parameter whose name consists of generic words.
     * @param string                   $name           - That name without the dollar sign.
     * @param FunctionLikeScope        $scope          - Function, method or closure that declares the parameter.
     * @param IdentifierFindingContext $findingContext - Supplies the generic words, the tokenizer and the parent lookup.
     *
     * @return bool - False when only the generic word itself says what is passed.
     */
    public static function explainsParameter(Param $parameter, string $name, FunctionLikeScope $scope, IdentifierFindingContext $findingContext): bool
    {
        $callable = $scope->node;

        if (self::isValueBesideItsKey($name, $callable, $findingContext->genericTokens) || self::isNamedAfterItsType($name, $parameter->type)) {
            return true;
        }

        // A promoted parameter declares a property, and other code only ever sees that property.
        if ($parameter->isPromoted()) {
            return self::explainsMember($name);
        }

        if (!$callable instanceof ClassMethod && !$callable instanceof Function_) {
            return false;
        }

        // `addItem($item)` takes the item its name mentions. If a word should change there, it is the method's.
        $words = $findingContext->tokenizer->tokenize($callable->name->toString());
        if (array_diff($findingContext->tokenizer->tokenize($name), $words) === []) {
            return true;
        }

        $owner = $callable->getAttribute('parent');
        if (!$callable instanceof ClassMethod || !$owner instanceof ClassLike) {
            return false;
        }

        // A constructor parameter that fills the property of the same name is judged there. Other names can be inherited.
        return $callable->name->toLowerString() === '__construct'
            ? $owner->getProperty($name) !== null
            : !$callable->isPrivate() && $findingContext->parents->hasParameter($findingContext->analysisUnit, $owner, $callable->name->toString(), $name);
    }

    /**
     * Reports whether a property or method is clear because code always reads it together with its object.
     * PHP itself uses the name this way for the `value` of a backed enum.
     *
     * @param string    $name - Member name without a dollar sign.
     * @param Node|null $type - Declared type of a property; null for a method or an untyped property.
     *
     * @return bool - True for a member called `value`, or for a property named after its class type.
     */
    public static function explainsMember(string $name, ?Node $type = null): bool
    {
        return strtolower($name) === self::VALUE || self::isNamedAfterItsType($name, $type);
    }

    /**
     * Reports whether a loop pairs its value with a named key, as in `foreach ($headers as $name => $value)`.
     *
     * @param Foreach_     $foreach       - Loop to read.
     * @param list<string> $genericTokens - Lowercase words that explain nothing as a key.
     *
     * @return bool - False without a key, or when the loop's value has another name.
     */
    public static function explainsLoop(Foreach_ $foreach, array $genericTokens): bool
    {
        return $foreach->keyVar instanceof Variable
            && is_string($foreach->keyVar->name)
            && $foreach->valueVar instanceof Variable
            && $foreach->valueVar->name === self::VALUE
            && !in_array(strtolower($foreach->keyVar->name), $genericTokens, true);
    }

    /**
     * Reports whether `$value` follows the parameter it belongs to, or stands before `$key` as in collection callbacks.
     *
     * @param string       $name          - Parameter name without the dollar sign.
     * @param FunctionLike $callable      - Function, method or closure that declares the parameter.
     * @param list<string> $genericTokens - Lowercase words that explain nothing as a neighbour.
     *
     * @return bool - True only for the name `value`.
     */
    private static function isValueBesideItsKey(string $name, FunctionLike $callable, array $genericTokens): bool
    {
        if (strtolower($name) !== self::VALUE) {
            return false;
        }

        $parameters = array_values($callable->getParams());
        $names      = array_map(static fn (Param $other): string => $other->var instanceof Variable && is_string($other->var->name) ? strtolower($other->var->name) : '', $parameters);
        $position   = (int)array_search(self::VALUE, $names, true);

        if (($names[$position + 1] ?? null) === 'key') {
            return true;
        }
        if ($position === 0) {
            return false;
        }

        // An object such as `Builder $query` is no key. Callbacks get such pairs from a library, as in `function (Options $options, $value)`.
        $followsObject = $parameters[$position - 1]->type instanceof Name && ($callable instanceof ClassMethod || $callable instanceof Function_);

        return !$followsObject && !in_array($names[$position - 1], $genericTokens, true);
    }

    /**
     * Reports whether a name repeats the end of its class type, as in `LogEntry $entry` or `SplFileInfo $info`.
     *
     * @param string    $name - Parameter or property name without the dollar sign.
     * @param Node|null $type - Declared type; built-in types and unions explain nothing.
     *
     * @return bool - True when the type tells the reader what the value is.
     */
    private static function isNamedAfterItsType(string $name, ?Node $type): bool
    {
        $class = $type instanceof NullableType ? $type->type : $type;

        return $class instanceof Name && str_ends_with(strtolower($class->getLast()), strtolower($name));
    }
}

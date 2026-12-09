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
use PhpParser\Node\Stmt;

/**
 * Flags JWT code that turns signature verification off, or decodes claims without it and then uses them.
 *
 * A JWT whose signature is never checked can be forged by anyone, so its claims must not decide who a caller is.
 * A recognised no-verify mode gets a finding. For a decode-only call, the rule checks that verification covers each use outside logging.
 * Runs per file over the firebase/php-jwt, lcobucci/jwt and namshi/jose APIs and web-token's None algorithm. Warning, medium confidence.
 */
final class JwtVerifyBypassRule implements RuleInterface
{
    /**
     * Stable rule identifier for JWT verification bypass findings.
     */
    public const ID = 'security.jwt-verify-bypass';

    /**
     * Classes whose static decode($jwt, $key, $verify) skips the signature check when $verify is false: firebase/php-jwt 1.x.
     *
     * @var list<string> - A short name matches the class in any namespace.
     */
    private const VERIFY_FLAG_CLASSES = ['JWT'];

    /**
     * Signer and algorithm classes that accept a token with no signature.
     *
     * @var list<string> - Fully-qualified class names.
     */
    private const UNSIGNED_ALGORITHMS = ['Lcobucci\\JWT\\Signer\\None', 'Jose\\Component\\Signature\\Algorithm\\None'];

    /**
     * lcobucci/jwt parsers, whose parse() reads a token without checking its signature.
     *
     * @var list<string> - Fully-qualified class names.
     */
    private const PARSER_CLASSES = ['Lcobucci\\JWT\\Parser', 'Lcobucci\\JWT\\Token\\Parser'];

    /**
     * namshi/jose classes whose static load($jwt, $allowUnsecure) reads a token without checking it.
     *
     * @var list<string> - Fully-qualified class names.
     */
    private const LOADER_CLASSES = ['Namshi\\JOSE\\JWS', 'Namshi\\JOSE\\SimpleJWS'];

    /**
     * PSR-3 log-level method names, matched on any receiver; a token that reaches only these or LOG_FUNCTIONS stays quiet.
     *
     * @var list<string> - Lower-case method names.
     */
    private const LOG_METHODS = ['alert', 'critical', 'debug', 'emergency', 'error', 'info', 'log', 'notice', 'warning'];

    /**
     * Global functions that write a log line.
     *
     * @var list<string> - Lower-case function names.
     */
    private const LOG_FUNCTIONS = ['error_log', 'syslog'];

    /**
     * Describes the JWT verify-bypass rule for the registry and reports.
     *
     * @return RuleDefinition - Warning-level, medium-confidence security metadata, on by default, with its false-positive shapes.
     */
    public function definition(): RuleDefinition
    {
        // Medium confidence: verification may happen in another function the rule never follows.
        return new RuleDefinition(
            id:              self::ID,
            name:            'JWT signature not verified',
            pillar:          Pillar::Security,
            tier:            RuleTier::V01,
            defaultSeverity: Severity::Warning,
            confidence:      Confidence::Medium,
            description:     'Flags JWT code that turns signature checks off, such as JWT::decode() with a false verify flag or an unsecured '
                             . 'signer, and tokens parsed without verification whose claims the same function uses beyond logging.',
            falsePositiveShapes: [
                [
                    'shape'      => 'A token parsed in one function and verified in another, such as a parse helper whose caller validates the result.',
                    'mitigation' => 'The rule reads one function at a time, so verify the token in the function that parses it, or suppress the finding with a reason.',
                ],
            ],
        );
    }

    /**
     * Reports each recognised no-verify mode and each decode-only call whose result is used without a recognised verification check.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file whose JWT calls are checked.
     * @param RuleContext  $ruleContext - Unused; the rule interface requires it, and this rule reads no options or project root.
     *
     * @return list<Finding> - One finding per bypass; empty when the file has none.
     */
    public function analyse(AnalysisUnit $analysisUnit, RuleContext $ruleContext): array
    {
        $findings = [];
        foreach (NodeIndex::nodesOfAny($analysisUnit, [Expr\StaticCall::class, Expr\MethodCall::class, Expr\New_::class]) as $node) {
            $noVerify = $this->noVerifyMode($analysisUnit, $node);
            if ($noVerify !== null) {
                $findings[] = $this->finding($analysisUnit, $node, $noVerify, 'JWT signature verification turned off');
                continue;
            }

            $decodeOnly = $this->decodeOnlyApi($analysisUnit, $node);
            if ($decodeOnly !== null && !$this->isVerifiedOrOnlyLogged($analysisUnit, $node)) {
                $findings[] = $this->finding($analysisUnit, $node, $decodeOnly, 'JWT claims read without signature verification');
            }
        }

        return $findings;
    }

    /**
     * Names the API when a call or constructor turns signature verification off.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file, searched for the verify flag's assignments.
     * @param Node         $node - Static call, method call or constructor.
     *
     * @return string|null - The API shown in the finding; null when the node keeps verification on.
     */
    private function noVerifyMode(AnalysisUnit $analysisUnit, Node $node): ?string
    {
        if ($node instanceof Expr\New_) {
            return SecurityNodeHelper::hasMatchingClassName($node->class, self::UNSIGNED_ALGORITHMS) ? 'unsigned None algorithm' : null;
        }

        if (!$node instanceof Expr\StaticCall) {
            return null;
        }

        $method = SecurityNodeHelper::methodName($node);
        if ($method === 'forunsecuredsigner' && SecurityNodeHelper::hasMatchingClassName($node->class, ['Lcobucci\\JWT\\Configuration'])) {
            return 'Configuration::forUnsecuredSigner()';
        }

        $allowUnsecure = $method === 'load' && SecurityNodeHelper::hasMatchingClassName($node->class, self::LOADER_CLASSES)
            ? SecurityNodeHelper::argumentValue($node->args, 1) : null;
        if ($allowUnsecure instanceof Expr\ConstFetch && $allowUnsecure->name->toLowerString() === 'true') {
            return 'JWS::load() with unsecure tokens allowed';
        }

        $verifyFlag = $method === 'decode' && SecurityNodeHelper::hasMatchingClassName($node->class, self::VERIFY_FLAG_CLASSES)
            ? SecurityNodeHelper::argumentValue($node->args, 2) : null;

        return $verifyFlag !== null && $this->mayBeFalse($analysisUnit, $verifyFlag) ? 'JWT::decode() with verification off' : null;
    }

    /**
     * Reports whether a verify flag is false, or is a local that some assignment in its scope sets to false.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file searched for the local's assignments.
     * @param Expr         $flag - Third argument of JWT::decode().
     *
     * @return bool - True for a false-like literal or a local assigned one anywhere in its scope; false otherwise.
     */
    private function mayBeFalse(AnalysisUnit $analysisUnit, Expr $flag): bool
    {
        if (SecurityNodeHelper::isFalseLike($flag)) {
            return true;
        }

        if (!$flag instanceof Expr\Variable || !is_string($flag->name)) {
            return false;
        }

        $scope = SecurityNodeHelper::enclosingFunctionLike($flag);
        foreach (NodeIndex::nodesOf($analysisUnit, Expr\Assign::class) as $assign) {
            $isSameLocal = $assign->var instanceof Expr\Variable && $assign->var->name === $flag->name;
            // A false written in any branch, such as one security level of a switch, is a path that skips verification.
            if ($isSameLocal && SecurityNodeHelper::enclosingFunctionLike($assign) === $scope && SecurityNodeHelper::isFalseLike($assign->expr)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Names the API when a call reads a token without checking its signature.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file, searched for the parser local's assignments.
     * @param Node         $node - Static call, method call or constructor.
     *
     * @return string|null - The API shown in the finding; null for any other call.
     */
    private function decodeOnlyApi(AnalysisUnit $analysisUnit, Node $node): ?string
    {
        if ($node instanceof Expr\StaticCall && SecurityNodeHelper::methodName($node) === 'load'
            && SecurityNodeHelper::hasMatchingClassName($node->class, self::LOADER_CLASSES)) {
            return 'JWS::load()';
        }

        $isParse = $node instanceof Expr\MethodCall && SecurityNodeHelper::methodName($node) === 'parse';

        return $isParse && $this->isParser($analysisUnit, $node->var) ? 'Parser::parse()' : null;
    }

    /**
     * Reports whether a receiver is an lcobucci/jwt parser.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file searched for a local's assignments.
     * @param Expr         $receiver - Receiver of a parse() call.
     *
     * @return bool - True for a parser construction, a no-argument parser() call on any receiver, as lcobucci's Configuration offers,
     *   or a local only ever assigned one of those.
     */
    private function isParser(AnalysisUnit $analysisUnit, Expr $receiver): bool
    {
        if ($receiver instanceof Expr\New_) {
            return SecurityNodeHelper::hasMatchingClassName($receiver->class, self::PARSER_CLASSES);
        }

        if ($receiver instanceof Expr\MethodCall) {
            return SecurityNodeHelper::methodName($receiver) === 'parser' && $receiver->args === [];
        }

        if (!$receiver instanceof Expr\Variable || !is_string($receiver->name)) {
            return false;
        }

        $scope   = SecurityNodeHelper::enclosingFunctionLike($receiver);
        $isProven = false;
        foreach (NodeIndex::nodesOf($analysisUnit, Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Expr\Variable && $assign->var->name === $receiver->name && SecurityNodeHelper::enclosingFunctionLike($assign) === $scope) {
                // A local assigned anything else as well is not proven to be a parser.
                if ($assign->expr instanceof Expr\Variable || !$this->isParser($analysisUnit, $assign->expr)) {
                    return false;
                }

                $isProven = true;
            }
        }

        return $isProven;
    }

    /**
     * Reports whether a decode-only call's token is verified in the same function, or reaches only logging calls.
     *
     * @param AnalysisUnit $analysisUnit - Parsed file searched for the token's uses.
     * @param Node         $call - Decode-only call.
     *
     * @return bool - True when the token is verified, only logged or never read in the function itself, where a read inside a closure or
     *   arrow function does not count; false when it is used otherwise, or is returned, passed on or chained straight away.
     */
    private function isVerifiedOrOnlyLogged(AnalysisUnit $analysisUnit, Node $call): bool
    {
        $assign = $call->getAttribute('parent');
        // A token returned, passed on or chained straight away leaves this function, so the rule cannot see it verified.
        if (!$assign instanceof Expr\Assign || $assign->expr !== $call || !$assign->var instanceof Expr\Variable || !is_string($assign->var->name)) {
            return false;
        }

        $uses = $this->localUses($analysisUnit, $assign->var->name, SecurityNodeHelper::enclosingFunctionLike($call), $assign->var);
        $checks = [];
        $reads = [];
        foreach ($uses as $use) {
            if ($use->getStartFilePos() <= $assign->getEndFilePos()) {
                continue;
            }
            $check = $this->verificationCall($use, $call);
            if ($check !== null) {
                $checks[] = $check;
            } elseif (!$this->isInsideLogCall($use)) {
                $reads[] = $use;
            }
        }

        foreach ($reads as $read) {
            foreach ($checks as $check) {
                if ($this->verificationCovers($check, $read)) {
                    continue 2;
                }
            }

            return false;
        }

        return true;
    }

    /**
     * Lists the reads of a local in one scope, leaving out every assignment to it.
     *
     * @param AnalysisUnit      $analysisUnit - Parsed file.
     * @param string            $name - Local name.
     * @param FunctionLike|null $scope - Function, method or closure the local belongs to; null for file-level code.
     * @param Expr\Variable     $target - The assignment target, which is not a read.
     *
     * @return list<Expr\Variable> - Every occurrence of the local in the scope that is not an assignment target.
     */
    private function localUses(AnalysisUnit $analysisUnit, string $name, ?FunctionLike $scope, Expr\Variable $target): array
    {
        $uses = [];
        foreach (NodeIndex::nodesOf($analysisUnit, Expr\Variable::class) as $variable) {
            $parent     = $variable->getAttribute('parent');
            $isAssigned = $parent instanceof Expr\Assign && $parent->var === $variable;
            if ($variable !== $target && !$isAssigned && $variable->name === $name && SecurityNodeHelper::enclosingFunctionLike($variable) === $scope) {
                $uses[] = $variable;
            }
        }

        return $uses;
    }

    /**
     * Identifies a known verification API receiving this decoded value.
     * @param Expr\Variable $use - Read of the decoded token.
     * @param Node $decode - Call that supplied the token and identifies its library.
     * @return Expr\MethodCall|null - Recognized check, or null for an ordinary token use.
     */
    private function verificationCall(Expr\Variable $use, Node $decode): ?Expr\MethodCall
    {
        $parent = $use->getAttribute('parent');
        $call = $parent instanceof Node\Arg ? $parent->getAttribute('parent') : $parent;
        if (!$call instanceof Expr\MethodCall) {
            return null;
        }

        $method = SecurityNodeHelper::methodName($call);
        if ($decode instanceof Expr\StaticCall) {
            return $call->var === $use && $call->args !== [] && $method === 'verify' ? $call : null;
        }

        return $parent instanceof Node\Arg && ($call->args[0] ?? null) === $parent && count($call->args) > 1
            && in_array($method, ['assert', 'validate'], true) && $this->isKnownValidator($call->var, $decode) ? $call : null;
    }

    /**
     * Recognizes a validator constructed directly or paired with a configuration's parser.
     * @param Expr $receiver - Receiver of the assertion or boolean validation call.
     * @param Node $decode - Token producer whose configuration can identify the validator.
     * @return bool - True when the receiver has visible lcobucci validator evidence.
     */
    private function isKnownValidator(Expr $receiver, Node $decode): bool
    {
        if ($receiver instanceof Expr\New_) {
            return SecurityNodeHelper::hasMatchingClassName($receiver->class, ['Lcobucci\\JWT\\Validation\\Validator']);
        }

        if (!$receiver instanceof Expr\MethodCall || SecurityNodeHelper::methodName($receiver) !== 'validator' || $receiver->args !== []) {
            return false;
        }

        $parser = $decode instanceof Expr\MethodCall ? $decode->var : null;

        return $parser instanceof Expr\MethodCall && SecurityNodeHelper::methodName($parser) === 'parser'
            && $receiver->var instanceof Expr\Variable && is_string($receiver->var->name)
            && $parser->var instanceof Expr\Variable && $parser->var->name === $receiver->var->name;
    }

    /**
     * Checks whether successful validation is required before a particular token read.
     * @param Expr\MethodCall $check - Known assertion or boolean check for this token.
     * @param Expr\Variable $read - Token use outside verification or logging.
     * @return bool - True for a preceding assertion, a successful branch, or a preceding guard whose failure stops execution.
     */
    private function verificationCovers(Expr\MethodCall $check, Expr\Variable $read): bool
    {
        $parent = $check->getAttribute('parent');
        if (SecurityNodeHelper::methodName($check) === 'assert') {
            return $parent instanceof Stmt\Expression && $parent->expr === $check && $this->followsGuard($parent, $read);
        }

        if ($parent instanceof Stmt\If_ && $parent->cond === $check) {
            return $this->isInSuccessfulBranch($parent, $read);
        }

        $guard = $parent instanceof Expr\BooleanNot ? $parent->getAttribute('parent') : null;
        if (!$guard instanceof Stmt\If_ || $guard->cond !== $parent) {
            return false;
        }

        $last = $guard->stmts[array_key_last($guard->stmts)] ?? null;
        $stops = $last instanceof Stmt\Return_ || ($last instanceof Stmt\Expression
            && ($last->expr instanceof Expr\Throw_ || $last->expr instanceof Expr\Exit_));

        return $stops && $this->followsGuard($guard, $read);
    }

    /**
     * Checks that the read follows a guard within its block and cannot take a sibling branch around it.
     * @param Stmt $guard - Assertion or a guard with a terminating failure branch.
     * @param Node $read - Later token read.
     * @return bool - True if the guard precedes the read on its modeled path.
     */
    private function followsGuard(Stmt $guard, Node $read): bool
    {
        $scope = SecurityNodeHelper::enclosingFunctionLike($read);
        $ancestors = SecurityNodeHelper::ancestorIdsWithin($read, $scope);
        $block = $guard->getAttribute('parent');

        return $guard->getEndFilePos() < $read->getStartFilePos()
            && (!$block instanceof Node || $block === $scope || isset($ancestors[spl_object_id($block)]))
            && !SecurityNodeHelper::isSkippableBeforeSink($guard, $read, $scope, $ancestors);
    }

    /**
     * Checks whether a read sits within the body entered when a direct verification succeeds.
     * @param Stmt\If_ $guard - Conditional whose test is the verification call.
     * @param Node $read - Token read being checked.
     * @return bool - True for reads inside the conditional's true body.
     */
    private function isInSuccessfulBranch(Stmt\If_ $guard, Node $read): bool
    {
        $child = $read;
        while (($parent = $child->getAttribute('parent')) instanceof Node) {
            if ($parent === $guard) {
                return in_array($child, $guard->stmts, true);
            }
            $child = $parent;
        }

        return false;
    }


    /**
     * Reports whether a read of the token sits, at any depth, inside an argument of a logging call in the same statement.
     *
     * @param Expr\Variable $use - Read of the decoded token.
     *
     * @return bool - True inside a call to a PSR-3 log-level method on any receiver, a static one such as Log::info() included, or inside
     *   error_log() or syslog(); false otherwise.
     */
    private function isInsideLogCall(Expr\Variable $use): bool
    {
        $child = $use;
        $node = $use->getAttribute('parent');
        // Walk up through arguments and array entries, stopping at the statement or closure that holds the read.
        while ($node instanceof Node && !$node instanceof Node\Stmt && !$node instanceof FunctionLike) {
            $isLogMethod = ($node instanceof Expr\MethodCall || $node instanceof Expr\StaticCall)
                && in_array(SecurityNodeHelper::methodName($node), self::LOG_METHODS, true);
            $isLogFunction = $node instanceof Expr\FuncCall && in_array(SecurityNodeHelper::globalFunctionName($node), self::LOG_FUNCTIONS, true);
            if ($child instanceof Node\Arg && ($isLogMethod || $isLogFunction)) {
                return true;
            }

            $child = $node;
            $node = $node->getAttribute('parent');
        }

        return false;
    }

    /**
     * Builds the JWT verify-bypass finding.
     *
     * @param AnalysisUnit $analysisUnit - Unit being scanned; supplies the display path.
     * @param Node         $node - Call or constructor whose line anchors the finding.
     * @param string       $api - API shown in the message and metadata.
     * @param string       $problem - Whether verification is off or skipped.
     *
     * @return Finding - Warning-level, medium-confidence security finding with the API in its metadata.
     */
    private function finding(AnalysisUnit $analysisUnit, Node $node, string $api, string $problem): Finding
    {
        return new Finding(
            ruleId:      self::ID,
            message:     sprintf('%s: %s.', $problem, $api),
            filePath:    $analysisUnit->file->displayPath,
            line:        $node->getStartLine(),
            severity:    Severity::Warning,
            pillar:      Pillar::Security,
            tier:        RuleTier::V01,
            confidence:  Confidence::Medium,
            remediation: 'Verify the signature before trusting any claim: decode with a key, or validate a parsed token with a signature constraint, and never turn verification off outside tests.',
            metadata:    ['api' => $api],
        );
    }
}

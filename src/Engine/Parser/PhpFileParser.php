<?php

declare(strict_types=1);

namespace GruffPhp\Engine\Parser;

use GruffPhp\Engine\Source\SourceFile;
use GruffPhp\Rules\RuleRegistry;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpToken;
use Throwable;

/**
 * Reads source files into analysis units containing raw text, AST statements, retained tokens, and diagnostics.
 *
 * PHP parsing resolves names and connects parents; non-PHP and over-budget files retain text without an AST or tokens.
 * Read failures, caught parser failures and code nested too deeply to walk become diagnostics so callers can report unusable files.
 */
final readonly class PhpFileParser
{
    /**
     * Initial target size for lexing suppression comments in an over-budget file. A piece can extend to a safe line boundary.
     */
    private const DIRECTIVE_PIECE_BYTES = 262_144;

    /**
     * Levels of nodes inside nodes that a walk can follow. An array inside an array takes two, and each further term of a sum takes one.
     * With a coverage extension loaded, PHP can crash at twice this depth and leave no report.
     */
    private const MAX_NODE_DEPTH = 10_000;

    /**
     * Parser instance reused across files in a parsing pass.
     */
    private Parser $parser;

    /**
     * Builds the parser from a caller-supplied instance or the newest supported default.
     *
     * @param Parser|null       $parser   - Caller-supplied parser override, or null for the default parser.
     * @param RuleRegistry|null $registry - Known rule IDs for warning about unknown IDs in gruff suppression comments; null skips that check.
     */
    public function __construct(?Parser $parser = null, private ?RuleRegistry $registry = null)
    {

        $this->parser = $parser ?? (new ParserFactory())->createForNewestSupportedVersion();
    }

    /**
     * Reads source files; successful PHP parsing resolves names, connects parents, and retains comment tokens.
     *
     * Non-PHP and over-budget files retain only source; a failed read returns empty contents with a fatal diagnostic.
     * Caught parser or visitor failures retain source without an AST; PhpParser errors also retain the full token stream.
     *
     * @param SourceFile $file - File descriptor to parse.
     *
     * @param array{enabled: bool, maxLines: int, maxBytes: int, override: string}|null $deepScanBudget - Null gives PHP files no structural limit.
     *
     * @return AnalysisUnit - Retained contents and any read, parse, budget or suppression diagnostics.
     */
    public function parse(SourceFile $file, ?array $deepScanBudget = null): AnalysisUnit
    {
        $source = file_get_contents($file->absolutePath);

        // Unreadable input becomes a fatal diagnostic so the caller can report it without an AST.
        if ($source === false) {


            return new AnalysisUnit(
                $file,
                '',
                [],
                [],
                [new ParseDiagnostic('Unable to read file.', 1)],
            );
        }

        // A non-PHP file keeps its text for text-scanning rules but skips the AST and token work.
        if (!$file->isPhp()) {

            return new AnalysisUnit($file, $source, [], [], []);
        }

        // A NUL byte stops analysis of this file: the user gets a parse diagnostic at its line, and text rules see empty source.
        $nulOffset = strpos($source, "\0");
        if ($nulOffset !== false) {
            $line = substr_count(substr($source, 0, $nulOffset), "\n") + 1;

            return new AnalysisUnit(
                $file,
                '',
                [],
                [],
                [new ParseDiagnostic('PHP source contains a NUL byte.', $line)],
            );
        }

        $budgetDiagnostic = self::deepScanBudgetDiagnostic($file, $source, $deepScanBudget);
        // Keep the file available for text rules and report that the configured limit skipped structural analysis.
        if ($budgetDiagnostic instanceof ParseDiagnostic) {
            $directivePrefix = $this->sourceThroughLastPossibleUnknownDirective($source);
            return new AnalysisUnit($file, $source, [], [], [$budgetDiagnostic, ...$this->unknownSuppressionDiagnosticsInPieces($directivePrefix)]);
        }

        $directiveDiagnostics = $this->unknownSuppressionDiagnostics($source);

        try {

            $statements  = array_values($this->parser->parse($source) ?? []);
            $tooDeepLine = self::lineBelowMaxDepth($statements);
            if ($tooDeepLine !== null) {
                throw new Error('Source nests too deeply to analyse', ['startLine' => $tooDeepLine]);
            }

            $nodeTraverser = new NodeTraverser();
            $nodeTraverser->addVisitor(new NameResolver(null, ['preserveOriginalNames' => true, 'replaceNodes' => false]));
            $nodeTraverser->addVisitor(new ParentConnectingVisitor());
            /** @var list<\PhpParser\Node\Stmt> $traversed - Visitors preserve the parsed statement list shape. */
            $traversed = $nodeTraverser->traverse($statements);

            // Discard non-comment tokens after parsing to reduce the memory retained in each analysis unit.


            $commentTokens = [];

            // Retain only evidence the annotation and line-count rules can use after the AST is built.
            foreach ($this->parser->getTokens() as $token) {

                // Comment tokens preserve source intent without retaining identifiers and operators already described by the AST.
                if ($token->id === T_COMMENT || $token->id === T_DOC_COMMENT) {
                    $commentTokens[] = $token;
                }
            }


            return new AnalysisUnit($file, $source, $traversed, $commentTokens, $directiveDiagnostics);
        } catch (Error $error) {
            // A file with an unfinished PHP expression still reaches the report as a fatal diagnostic at the parser's best known line.

            return new AnalysisUnit(
                $file,
                $source,
                [],
                array_values($this->parser->getTokens()),
                [new ParseDiagnostic($error->getRawMessage(), max(1, $error->getStartLine())), ...$directiveDiagnostics],
            );
        } catch (Throwable $throwable) {
            // If a caller-supplied parser throws before producing an AST, report a fatal error at line 1 and retain the source.

            return new AnalysisUnit(
                $file,
                $source,
                [],
                [],
                [new ParseDiagnostic($throwable->getMessage(), 1), ...$directiveDiagnostics],
            );
        }
    }

    /**
     * Looks for code that is nested deeper than a walk can follow, such as 12,000 arrays inside each other.
     * Everything below the limit is taken out of the tree, so a caller must not use a tree that this method refused.
     *
     * @param list<Node> $statements - Parsed file that no visitor has walked yet.
     *
     * @return int|null - Line of the first code below the limit; null when a walk is safe.
     */
    private static function lineBelowMaxDepth(array $statements): ?int
    {
        $level = $statements;
        $line  = null;

        // Go down one level at a time instead of recursing, because recursion is what runs out of room.
        for ($levelsLeft = self::MAX_NODE_DEPTH; $level !== []; $levelsLeft--) {
            $line ??= $levelsLeft === 0 ? $level[0]->getStartLine() : null;
            $below  = [];
            foreach ($level as $node) {
                foreach ($node->getSubNodeNames() as $name) {
                    // Each level takes a token, so code with fewer tokens than levels left cannot reach the limit. That skips nearly all real code.
                    array_push($below, ...array_values(array_filter(
                        is_array($node->{$name}) ? $node->{$name} : [$node->{$name}],
                        static fn (mixed $child): bool => $child instanceof Node && $child->getEndTokenPos() - $child->getStartTokenPos() >= $levelsLeft,
                    )));
                    if ($line !== null) {
                        // PHP recurses to free a tree too, and crashes at about five times this depth.
                        unset($node->{$name});
                    }
                }
            }
            $level = $below;
        }

        return $line;
    }

    /**
     * Cheaply checks whether source may hold a gruff disable directive, so callers can skip the token scan for files without one.
     *
     * @param string $source - Raw file contents supplied by the parser or result cache.
     * @return bool - True when a comment scan may need to emit diagnostics.
     */
    public static function mayContainGruffDirective(string $source): bool
    {
        // Match the marker and one supported directive before paying for tokenization.
        return preg_match('/\bgruff\s*:\s*disable(?:-next|-file)?\s*=/i', $source) === 1;
    }

    /**
     * Limit native tokenization on oversized input to the last line that might produce a warning.
     * @param string $source - Raw PHP including code, comments and literals.
     * @return string - Source through the last candidate line. Empty when the catalogue is unavailable or no line needs tokenization.
     */
    private function sourceThroughLastPossibleUnknownDirective(string $source): string
    {
        // Without a rule catalogue there is no way to warn that an ID is unknown.
        if ($this->registry === null) {
            return '';
        }
        $offset = $lineEnd = $lastCandidateEnd = 0;
        // Match directive prefixes separately so a second comment on the same line is also checked.
        while (preg_match('/\bgruff\s*:\s*disable(?:-next|-file)?\s*=/i', $source, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $offset = $match[0][1] + strlen($match[0][0]);
            // Read the rest of this physical line so later directives on the same line keep their position.
            if ($offset > $lineEnd) {
                $lineEnd = $offset + strcspn($source, "\r\n", $offset);
            }
            // Leave long or ambiguous directive lists for the PHP lexer, which can distinguish a comment from a string.
            if ($lineEnd - $offset > 1024) {
                $lastCandidateEnd = $lineEnd;
                continue;
            }
            // A single directive may name several rules, including one the user misspelled.
            foreach (explode(',', substr($source, $offset, $lineEnd - $offset)) as $rawId) {
                // Retain the source through this line so the lexer can confirm whether the candidate is a real suppression.
                if (!$this->registry->has(trim($rawId))) {
                    $lastCandidateEnd = $lineEnd;
                    break;
                }
            }
        }
        return substr($source, 0, $lastCandidateEnd);
    }

    /**
     * Warns about unknown rule IDs in gruff suppression comments, whether or not any finding would be suppressed.
     *
     * @param string $source - PHP source whose tokens identify real comments.
     * @return list<ParseDiagnostic> - One nonfatal warning per well-formed unregistered ID; empty without a registry or a directive marker.
     */
    private function unknownSuppressionDiagnostics(string $source): array
    {
        if ($this->registry === null || !self::mayContainGruffDirective($source)) {
            return [];
        }

        $diagnostics = [];
        foreach (PhpToken::tokenize($source) as $token) {
            // Only real comments count, so a directive-like string literal raises no warning.
            if (!$token->is([T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }

            array_push($diagnostics, ...$this->unknownCommentIds($token));
        }

        return $diagnostics;
    }

    /**
     * Warns about unknown rule IDs in an over-budget file while holding the tokens of only one piece of it at a time.
     *
     * Intermediate pieces end on a line where the next piece can resume in PHP code or inline HTML.
     * A piece that ends inside a string, comment or heredoc is retried with a larger target size.
     *
     * @param string $source - Prefix of an over-budget PHP file, through its last line that may name an unknown ID.
     *
     * @return list<ParseDiagnostic> - One nonfatal warning per well-formed unregistered ID; empty without a registry or a directive marker.
     */
    private function unknownSuppressionDiagnosticsInPieces(string $source): array
    {
        if ($this->registry === null || !self::mayContainGruffDirective($source)) {
            return [];
        }

        $diagnostics = [];
        $length = strlen($source);
        $start = $linesBefore = 0;
        $lexerPrefix = '';
        $size = self::DIRECTIVE_PIECE_BYTES;
        while ($start < $length) {
            $newline = $start + $size < $length ? strpos($source, "\n", $start + $size) : false;
            $end = $newline === false ? $length : $newline + 1;
            $tokens = PhpToken::tokenize($lexerPrefix . substr($source, $start, $end - $start));
            $lastId = $tokens === [] ? T_WHITESPACE : $tokens[count($tokens) - 1]->id;
            // A piece cut inside a string, comment or heredoc would lex differently on its own, so lex a longer piece instead.
            if ($end < $length && !self::canSplitAfter($tokens, $lastId)) {
                $size *= 2;
                continue;
            }

            foreach ($tokens as $token) {
                // Everything after `__halt_compiler()` is data, so neither this piece nor a later one holds more comments.
                if ($token->id === T_HALT_COMPILER) {
                    return $diagnostics;
                }
                // Only real comments count, so a directive-like string literal raises no warning.
                if ($token->is([T_COMMENT, T_DOC_COMMENT])) {
                    array_push($diagnostics, ...$this->unknownCommentIds(new PhpToken($token->id, $token->text, $token->line + $linesBefore)));
                }
            }
            // Tokenize starts in inline HTML. Supply an opening tag when the next piece must resume in PHP code, without adding a line.
            $lexerPrefix = in_array($lastId, [T_INLINE_HTML, T_CLOSE_TAG], true) ? '' : '<?php ';
            $linesBefore += substr_count($source, "\n", $start, $end - $start);
            $start = $end;
            $size = self::DIRECTIVE_PIECE_BYTES;
        }

        return $diagnostics;
    }

    /**
     * Checks whether a chunk ends at a token boundary outside string interpolation.
     *
     * @param array<PhpToken> $tokens - Tokens lexed from the beginning of the current chunk.
     * @param int $lastId - Final token's PHP token ID.
     *
     * @return bool - True when the next chunk can resume in ordinary PHP or inline HTML.
     */
    private static function canSplitAfter(array $tokens, int $lastId): bool
    {
        if (!in_array($lastId, [T_WHITESPACE, T_OPEN_TAG, T_INLINE_HTML, T_CLOSE_TAG], true)) {
            return false;
        }

        // Whitespace inside a braced interpolation has the same token ID as ordinary PHP whitespace.
        $depth = 0;
        foreach ($tokens as $token) {
            if ($token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) || ($depth > 0 && $token->is('{'))) {
                ++$depth;
            } elseif ($depth > 0 && $token->is('}')) {
                --$depth;
            }
        }

        return $depth === 0;
    }

    /**
     * Checks the IDs in each gruff directive of one comment; other tools' directives in the same comment are ignored.
     *
     * @param PhpToken $token - One comment or docblock token from the scanned file.
     * @return list<ParseDiagnostic> - Nonfatal warnings, each anchored to its directive's line.
     */
    private function unknownCommentIds(PhpToken $token): array
    {
        // Drop a closing `*/`, which would otherwise join the last ID and hide it from the check.
        $comment = str_ends_with($token->text, '*/') ? substr($token->text, 0, -2) : $token->text;
        // A docblock can hold one directive per line, and each one suppresses findings, so each one is checked.
        preg_match_all('/\bgruff\s*:\s*disable(?:-next|-file)?\s*=([^\r\n]*)/i', $comment, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $diagnostics = [];
        foreach ($matches as $match) {
            $line = $token->line + substr_count($comment, "\n", 0, $match[0][1]);
            array_push($diagnostics, ...$this->unknownDirectiveIds($match[1][0], $line));
        }

        return $diagnostics;
    }

    /**
     * Checks one directive's ID list against the registry and warns about each unknown ID.
     *
     * @param string $list - Text after the directive's `=`, up to the end of its line.
     * @param int $line - Source line of the directive.
     * @return list<ParseDiagnostic> - One nonfatal warning per well-formed unregistered ID; none for a list with an empty entry.
     */
    private function unknownDirectiveIds(string $list, int $line): array
    {
        // Drop a trailing note that starts with whitespace and `-`, `--` or `#`, so only the IDs are checked.
        $ids = preg_replace('/\s+(?:--?|#).*$/', '', $list) ?? '';
        $diagnostics = [];
        foreach (array_map(trim(...), explode(',', $ids)) as $id) {
            // An empty entry, as in `a,,b` or a trailing comma, marks the list malformed, so it raises no warnings at all.
            if ($id === '') {
                return [];
            }
            // Check only complete lowercase IDs, leaving other directive syntax alone.
            if (preg_match('/^[a-z][a-z0-9]*(?:[.-][a-z0-9]+)*$/D', $id) !== 1 || $this->registry?->has($id)) {
                continue;
            }

            $diagnostics[] = new ParseDiagnostic(
                "Unknown gruff rule ID \"$id\" in suppression comment.",
                $line,
                'suppression-unknown-rule',
                false,
            );
        }

        return $diagnostics;
    }

    /**
     * Describes a PHP file whose raw source crosses either structural-analysis bound.
     *
     * @param SourceFile $file   - Discovered file under consideration; a non-PHP source is never bounded.
     * @param string     $source - Raw contents, measured in lines and bytes against the budget.
     *
     * @param array{enabled: bool, maxLines: int, maxBytes: int, override: string}|null $deepScanBudget - Limits; null disables the guard.
     *
     * @return ParseDiagnostic|null - Nonfatal limit notice, or null for non-PHP input, no enabled budget, or counts within both limits.
     */
    public static function deepScanBudgetDiagnostic(
        SourceFile $file,
        string $source,
        ?array $deepScanBudget,
    ): ?ParseDiagnostic {
        // Text inputs have no structural budget. PHP can also run unbounded when the caller or config disables it.
        if (!$file->isPhp() || $deepScanBudget === null || !$deepScanBudget['enabled']) {
            return null;
        }

        $lineCount = substr_count($source, "\n") + (int)($source !== '' && !str_ends_with($source, "\n"));
        $byteCount = strlen($source);
        // A PHP file at the configured line and byte limits still gets a structural scan.
        if ($lineCount <= $deepScanBudget['maxLines'] && $byteCount <= $deepScanBudget['maxBytes']) {
            return null;
        }

        return new ParseDiagnostic(
            sprintf(
                'path=%s; lines=%d; bytes=%d; maxLines=%d; maxBytes=%d; override=%s. Text-level rules (size, sensitive-data, config) still ran; masking, block parsing, AST walking, and other deep script analysis were skipped.',
                $file->displayPath,
                $lineCount,
                $byteCount,
                $deepScanBudget['maxLines'],
                $deepScanBudget['maxBytes'],
                $deepScanBudget['override'],
            ),
            1,
            'bounded-deep-scan',
            false,
        );
    }
}

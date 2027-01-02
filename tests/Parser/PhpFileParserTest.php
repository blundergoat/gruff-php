<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Parser;

use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Engine\Parser\SyntaxTree;
use GruffPhp\Engine\Source\SourceFile;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitor\NameResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionNamedType;
use SplFileInfo;

/**
 * Covers conversion of PHP source fixtures into analysis units.
 *
 * Checks syntax-error and nesting diagnostics, and nonfatal limits on structural parsing.
 * Checks that text-source fixtures remain unbounded and have no diagnostics.
 */
final class PhpFileParserTest extends TestCase
{
    /**
     * Discover concrete node types from the installed parser so upgrades exercise new classes too.
     *
     * @return iterable<string, array{class-string<Node>}> - One case per concrete node, excluding aliases.
     */
    public static function parserNodeClasses(): iterable
    {
        $directory = dirname((string) (new ReflectionClass(Node::class))->getFileName()) . '/Node/';
        $files = new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($files) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($directory), -4);
            $class = Node::class . '\\' . str_replace('/', '\\', $relative);
            if (is_a($class, Node::class, true)) {
                $reflection = new ReflectionClass($class);
                if ($reflection->isInstantiable() && $reflection->getName() === $class) {
                    yield $class => [$class];
                }
            }
        }
    }

    /**
     * Put distinct nodes in every child slot. NodeFinder uses php-parser's NodeTraverser, so a skipped field or
     * a different order changes the object list. The synthetic shapes test traversal without resolving names.
     *
     * @param class-string<Node> $class - Concrete parser node to exercise.
     *
     * @return void - Checks the initial walk and the later subtree walk against the same preorder.
     */
    #[DataProvider('parserNodeClasses')]
    public function testEveryParserNodeMatchesTheTraverser(string $class): void
    {
        $reflection = new ReflectionClass($class);
        $root = $reflection->newInstanceWithoutConstructor();
        foreach ($root->getSubNodeNames() as $field) {
            $type = $reflection->getProperty($field)->getType();
            $root->{$field} = self::childFixture($type instanceof ReflectionNamedType ? $type->getName() : null);
        }

        $expected = (new NodeFinder())->findInstanceOf([$root], Node::class);
        self::assertSame($expected, SyntaxTree::flatten([$root]));
        self::assertSame($expected, SyntaxTree::connect([$root], $this->createStub(NameResolver::class)));
    }

    /**
     * Fill structural fields without using the production list of leaves or ignored flags.
     *
     * @param string|null $type - Native property type, or null for an untyped child slot.
     *
     * @return mixed - A compatible child, ordered pair of children or scalar flag.
     */
    private static function childFixture(?string $type): mixed
    {
        return match ($type) {
            'bool' => true,
            'int' => 1,
            'float' => 1.0,
            'string' => 'text',
            'array' => [new Node\Stmt\Nop(), new Node\Stmt\Nop()],
            Node\Name::class => new Node\Name('T'),
            Node\Identifier::class => new Node\Identifier('id'),
            Node\VarLikeIdentifier::class => new Node\VarLikeIdentifier('field'),
            Node\Stmt\Else_::class => new Node\Stmt\Else_(),
            Node\Stmt\Finally_::class => new Node\Stmt\Finally_(),
            default => new Node\Expr\Variable('child'),
        };
    }

    /**
     * Verify suppression diagnostics honor the structural tokenization budget.
     * @return void - The bounded unit retains the real unknown warning and ignores its lookalike in a string.
     */
    public function testSuppressionTokenizationRespectsTheBudget(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'gruff-bound-');
        self::assertIsString($path);
        try {
            file_put_contents($path, "<?php\n// gruff:disable=example.unknown\necho 'gruff:disable=string.lookalike';\n" . str_repeat("\$value = 1;\n", 10000));
            $parser = new PhpFileParser(registry: \GruffPhp\Rules\RuleRegistry::defaults());
            $unit = $parser->parse(new SourceFile($path, 'Example.php', SourceFile::TYPE_PHP),
                ['enabled' => true, 'maxLines' => 1, 'maxBytes' => 1, 'override' => 'cli']);
            self::assertSame(['bounded-deep-scan', 'suppression-unknown-rule'], array_column($unit->diagnostics, 'type'));
            self::assertSame(2, $unit->diagnostics[1]->line);
        } finally {
            unlink($path);
        }
    }

    /**
     * Verify an over-budget file lexed in pieces reports the same directives as one lexed whole.
     * @return void - The real comments on both sides of a string that crosses the first piece's end are reported at their lines, and lookalikes are not.
     */
    public function testSuppressionPiecesKeepLexerStateAndLines(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'gruff-pieces-');
        self::assertIsString($path);
        $code = "<?php\n// gruff:disable=example.first\n";
        // The string opens in the last line of the first 256 KiB, so the first cut lands inside it and the piece must grow.
        $code .= str_repeat("\$value = 1;\n", intdiv(262_144 - strlen($code), 12));
        $code .= "\$text = 'open\n// gruff:disable=string.lookalike\nclose';\n// gruff:disable=example.second\n?>\n";
        // Inline HTML runs past the grown piece's end, so the next piece must start outside PHP.
        $html = str_repeat("<p>page</p>\n", intdiv(524_288 - strlen($code), 12) + 1000);
        $source = $code . $html . "<p>page</p> // gruff:disable=html.lookalike\n<?php\n/* gruff:disable=example.third */\n";
        $lineOf = static fn(string $marker): int => substr_count($source, "\n", 0, (int) strpos($source, $marker)) + 1;
        try {
            file_put_contents($path, $source);
            $parser = new PhpFileParser(registry: \GruffPhp\Rules\RuleRegistry::defaults());
            $unit = $parser->parse(new SourceFile($path, 'Example.php', SourceFile::TYPE_PHP),
                ['enabled' => true, 'maxLines' => 1, 'maxBytes' => 1, 'override' => 'cli']);
            $warnings = array_values(array_filter($unit->diagnostics, static fn($diagnostic) => $diagnostic->type === 'suppression-unknown-rule'));
            self::assertGreaterThan(262_144, strpos($source, "'open") + 6);
            self::assertSame([2, $lineOf('example.second'), $lineOf('example.third')], array_column($warnings, 'line'));
        } finally {
            unlink($path);
        }
    }

    /**
     * Keeps lexer state when a chunk ends on whitespace in a string's interpolated expression.
     * @return void - Asserts only the comment outside the string produces a diagnostic.
     */
    public function testSuppressionPiecesKeepBracedInterpolationIntact(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'gruff-interpolation-');
        self::assertIsString($path);
        $prefix = "<?php\n\$values = [1];\n";
        $prefix .= str_repeat("\$value = 1;\n", intdiv(262_144 - strlen($prefix), 12));
        $source = $prefix . '$label = "value {$values[' . "\n0]}\n// gruff:disable=string.lookalike\n\";\n"
            . "// gruff:disable=example.actual\n";
        try {
            file_put_contents($path, $source);
            $parser = new PhpFileParser(registry: \GruffPhp\Rules\RuleRegistry::defaults());
            $unit = $parser->parse(new SourceFile($path, 'Example.php', SourceFile::TYPE_PHP),
                ['enabled' => true, 'maxLines' => 1, 'maxBytes' => 1, 'override' => 'cli']);
            self::assertSame(['bounded-deep-scan', 'suppression-unknown-rule'], array_column($unit->diagnostics, 'type'));
            self::assertSame('Unknown gruff rule ID "example.actual" in suppression comment.', $unit->diagnostics[1]->message);
        } finally {
            unlink($path);
        }
    }

    /**
     * Checks that the valid fixture produces a populated analysis unit without parse errors.
     *
     * @return void - Asserts nonempty statements and tokens, a positive line count, and no parse errors.
     */
    public function testParsesValidPhpFileIntoAnalysisUnit(): void
    {
        $path = $this->fixturePath('mixed/alpha.php');
        $unit = (new PhpFileParser())->parse(new SourceFile($path, 'alpha.php'));

        self::assertFalse($unit->hasParseErrors());
        self::assertNotSame([], $unit->statements);
        self::assertNotSame([], $unit->tokens);
        self::assertGreaterThan(0, $unit->lineCount());
    }

    /**
     * Malformed PHP is represented by a parser diagnostic instead of parsed statements.
     *
     * @return void - Asserts one diagnostic with a nonempty message and positive line number, and no statements.
     */
    public function testReportsSyntaxErrorDiagnostic(): void
    {
        $path = $this->fixturePath('syntax-error/broken.php');
        $unit = (new PhpFileParser())->parse(new SourceFile($path, 'broken.php'));

        self::assertTrue($unit->hasParseErrors());
        self::assertSame([], $unit->statements);
        self::assertCount(1, $unit->diagnostics);
        self::assertGreaterThanOrEqual(1, $unit->diagnostics[0]->line);
        self::assertNotSame('', $unit->diagnostics[0]->message);
    }

    /**
     * Arrays nested thousands deep once ended the whole run without a report. Extra parentheses add no depth, so they still parse.
     *
     * @return void - Expects a parse error on the line that crosses the limit, and none for the parentheses.
     */
    public function testCodeNestedTooDeeplyIsRefused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'gruff-depth-');
        self::assertIsString($path);

        try {
            // PHP crashes on walking such a tree and, at this depth, on freeing it as well.
            self::assertNotFalse(file_put_contents($path, "<?php\n\$tree =\n" . str_repeat('[', 60_000) . str_repeat(']', 60_000) . ";\n"));
            $unit = (new PhpFileParser())->parse(new SourceFile($path, 'tree.php'));
            self::assertSame([], $unit->statements);
            self::assertSame([['parse-error', 'Source nests too deeply to analyse', 3, true]], array_map(static fn ($found): array => [$found->type, $found->message, $found->line, $found->isFatal], $unit->diagnostics));

            self::assertNotFalse(file_put_contents($path, "<?php\n\$total = " . str_repeat('(', 20_000) . '1' . str_repeat(')', 20_000) . ";\n"));
            $unit = (new PhpFileParser())->parse(new SourceFile($path, 'total.php'));
            self::assertSame([], $unit->diagnostics);
            self::assertCount(1, $unit->statements);
        } finally {
            unlink($path);
        }
    }

    /**
     * Checks the raw-text unit and diagnostic returned with both parsing limits set to one.
     *
     * @return void - Asserts retained source, no statements or tokens, and one nonfatal budget diagnostic.
     */
    public function testDeepScanBudgetProducesNonfatalRawTextUnit(): void
    {
        $path = $this->fixturePath('mixed/alpha.php');
        $unit = (new PhpFileParser())->parse(
            new SourceFile($path, 'alpha.php'),
            ['enabled' => true, 'maxLines' => 1, 'maxBytes' => 1, 'override' => 'cli'],
        );

        self::assertFalse($unit->hasParseErrors());
        self::assertTrue($unit->isDeepScanBounded());
        self::assertSame([], $unit->statements);
        self::assertSame([], $unit->tokens);
        self::assertNotSame('', $unit->source);
        self::assertCount(1, $unit->diagnostics);
        self::assertSame('bounded-deep-scan', $unit->diagnostics[0]->type);
        self::assertFalse($unit->diagnostics[0]->isFatal);
        self::assertStringContainsString('path=alpha.php;', $unit->diagnostics[0]->message);
        self::assertStringContainsString('maxLines=1; maxBytes=1; override=cli', $unit->diagnostics[0]->message);
    }

    /**
     * Accepts a newline-terminated source whose physical line count equals its budget.
     *
     * @return void - Asserts no bounded-scan diagnostic at the inclusive line limit.
     */
    public function testDeepScanBudgetCountsPhysicalLines(): void
    {
        $file = new SourceFile($this->fixturePath('mixed/alpha.php'), 'alpha.php');
        self::assertNull(PhpFileParser::deepScanBudgetDiagnostic(
            $file,
            "<?php\nreturn 1;\n",
            ['enabled' => true, 'maxLines' => 2, 'maxBytes' => 100, 'override' => 'cli'],
        ));
    }

    /**
     * Checks that a text-source fixture is unbounded with both parsing limits set to one.
     *
     * @return void - Asserts retained source and no budget or parse diagnostics.
     */
    public function testDeepScanBudgetDoesNotApplyToTextSources(): void
    {
        $path = $this->fixturePath('mixed/alpha.php');
        $unit = (new PhpFileParser())->parse(
            new SourceFile($path, 'alpha.php', SourceFile::TYPE_TEXT),
            ['enabled' => true, 'maxLines' => 1, 'maxBytes' => 1, 'override' => 'cli'],
        );

        self::assertFalse($unit->isDeepScanBounded());
        self::assertSame([], $unit->diagnostics);
        self::assertNotSame('', $unit->source);
    }

    /**
     * Resolve a parser fixture path.
     *
     * @param string $path - Fixture path relative to tests/Fixtures/Source.
     *
     * @return string - Canonical fixture path after asserting that realpath() returned a string.
     */
    private function fixturePath(string $path): string
    {
        $fixture = realpath(__DIR__ . '/../Fixtures/Source/' . $path);

        self::assertIsString($fixture);

        return $fixture;
    }
}

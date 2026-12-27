<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Rule;

use FilesystemIterator;
use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Engine\Source\SourceFile;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\DeadCode\UnusedPrivateConstantRule;
use GruffPhp\Rules\Docs\MissingConstantPhpdocRule;
use GruffPhp\Rules\Docs\MissingFilePhpdocRule;
use GruffPhp\Rules\Docs\MissingReadmeRule;
use GruffPhp\Rules\Docs\RegexCommentRule;
use GruffPhp\Rules\Docs\TodoDensityRule;
use GruffPhp\Rules\Modernisation\PublicPropertyRule;
use GruffPhp\Rules\Modernisation\ReadonlyPropertyCandidateRule;
use GruffPhp\Rules\Naming\ClassFileMismatchRule;
use GruffPhp\Rules\Naming\IdentifierQualityRule;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Rules\Security\ErrorSuppressionRule;
use GruffPhp\Rules\Security\SilentCatchRule;
use GruffPhp\Rules\Size\FileLengthRule;
use GruffPhp\Rules\TestQuality\DataProviderAnnotationRule;
use GruffPhp\Rules\TestQuality\EmptyDataProviderRule;
use GruffPhp\Rules\TestQuality\ExceptionTypeOnlyRule;
use GruffPhp\Rules\TestQuality\GlobalStateMutationRule;
use GruffPhp\Rules\TestQuality\PhpUnitDeprecationsNotFatalRule;
use GruffPhp\Rules\TestQuality\PrivateReflectionRule;
use GruffPhp\Rules\TestQuality\TestdoxReadabilityRule;
use GruffPhp\Rules\TestQuality\TestNamingConsistencyRule;
use GruffPhp\Rules\Waste\CommentedOutCodeRule;
use GruffPhp\Rules\Waste\EmptyMethodRule;
use GruffPhp\Rules\Waste\UnreachableCodeRule;
use GruffPhp\Rules\Waste\UnusedImportRule;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Pins code that a rule used to report by mistake, beside the closest code that still deserves the finding.
 * Expected values are the reported source lines, so a failure shows the code instead of a line number.
 */
final class RulePrecisionTest extends TestCase
{
    /**
     * Throwaway project that holds the files of one test.
     */
    private string $project = '';

    /**
     * Create an empty project directory.
     *
     * @return void - Leaves an existing, empty directory for the test to fill.
     */
    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/gruff-precision-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->project));
    }

    /**
     * Remove the project directory.
     *
     * @return void - Deletes every file the test wrote.
     */
    protected function tearDown(): void
    {
        foreach ($this->projectEntries() as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->project);
    }

    /**
     * PHP refuses a child that closes a property its parent opened, wherever that parent is declared.
     *
     * @return void - Expects only properties that the class itself introduces.
     */
    public function testPropertiesOpenedByAParentAreLeftToTheParent(): void
    {
        $reported = $this->reportedLines(PublicPropertyRule::ID, [
            'composer.json'                    => '{"autoload": {"psr-4": {"App\\\\": "src/"}}}',
            'src/HasTimestamps.php'            => "<?php\nnamespace App;\ntrait HasTimestamps { public bool \$timestamps = true; }\n",
            'src/Model.php'                    => "<?php\nnamespace App;\nabstract class Model {\n    use HasTimestamps;\n    public string \$table;\n    protected array \$hidden;\n}\n",
            'src/Order.php'                    => "<?php\nnamespace App;\nclass Order extends Model {\n    public string \$table = 'orders';\n    public bool \$timestamps = false;\n    public array \$hidden = [];\n    public int \$total;\n}\n",
            'wp/class-wp-widget.php'           => "<?php\nclass WP_Widget {\n    public \$name;\n}\n",
            'wp/widgets/class-text-widget.php' => "<?php\nclass Text_Widget extends WP_Widget {\n    public \$name;\n    public \$text;\n}\n",
        ]);

        self::assertSame(['public string $table;', 'public array $hidden = [];', 'public int $total;', 'public $name;', 'public $text;'], $reported);
    }

    /**
     * A scan of a small class must survive its parent, even one with two imports of the same name or arrays nested thousands deep.
     *
     * @return void - Expects the children's properties as well, as for any parent that cannot be found.
     */
    public function testAParentThatCannotBeReadSafelyChangesNothing(): void
    {
        $reported = $this->reportedLines(PublicPropertyRule::ID, [
            // The second section is a list by mistake, which must not stop the scan either.
            'composer.json'   => '{"autoload": {"psr-4": {"App\\\\": "src/"}}, "autoload-dev": {"psr-4": ["tests/"]}}',
            'src/Invoice.php' => "<?php\nnamespace App;\nclass Invoice extends Record {\n    public string \$name = 'invoices';\n}\n",
            'src/Order.php'   => "<?php\nnamespace App;\nclass Order extends Table {\n    public string \$name = 'orders';\n}\n",
            'src/Record.php'  => "<?php\nnamespace App;\nuse One\\Thing;\nuse Two\\Thing;\nclass Record {\n    public string \$name = 'records';\n}\n",
            'src/Table.php'   => "<?php\nnamespace App;\nclass Table {\n    public string \$name = '';\n    public const TREE = " . str_repeat('[', 12_000) . str_repeat(']', 12_000) . ";\n}\n",
        ]);

        self::assertSame(['public string $name = \'invoices\';', 'public string $name = \'orders\';'], $reported);
    }

    /**
     * An interface that only reads a property, or a parent that keeps writing to itself, does not stop the child from closing it.
     *
     * @return void - Expects the two properties that the child opened without need.
     */
    public function testAChildAnswersForPropertiesItsParentKeptClosed(): void
    {
        self::assertSame(['public string $name = \'\';', 'public string $code = \'\';'], $this->reportedLines(PublicPropertyRule::ID, ['Order.php' => <<<'PHP'
            <?php
            interface Named { public string $name { get; } public string $label { get; set; } }
            abstract class Coded { public protected(set) string $code = 'A1'; }
            class Order extends Coded implements Named {
                public string $name = '';
                public string $label = '';
                public string $code = '';
            }
            PHP]));
    }

    /**
     * A `set` hook sees every write, and a computed property stores nothing. A `get` hook alone guards neither.
     *
     * @return void - Expects the two properties that outside code can overwrite unchecked.
     */
    public function testPropertyHooksCanGuardWrites(): void
    {
        self::assertSame(['public string $name { get => trim($this->name); }', 'public int $tax;'], $this->reportedLines(PublicPropertyRule::ID, ['Price.php' => <<<'PHP'
            <?php
            class Price {
                public int $cents { set => max(0, $value); }
                public string $label { get => 'EUR ' . $this->cents; }
                public string $name { get => trim($this->name); }
                public int $tax;
            }
            PHP]));
    }

    /**
     * A readonly property accepts one plain write in the constructor. Every other write in the class is a fatal error.
     *
     * @return void - Expects only the properties that stay valid as readonly, and none when the project still supports PHP 7.4.
     */
    public function testReadonlyIsOfferedOnlyWhereTheClassKeepsWorking(): void
    {
        $source = <<<'PHP'
            <?php
            final class Report {
                private string $title;
                private string $format;
                private array $sorted;
                private string $copied;
                private string $twice;
                private int $count;
                private array $pair;
                private array $items;
                private array $rows;
                private array $shared;
                private ?string $cached;
                private bool $checked;
                public function __construct(string $title, array $rows) {
                    $this->title = $title;
                    if ($rows === []) { $this->format = 'empty'; } else { $this->format = 'table'; }
                    $this->sorted = $rows;
                    $this->copied = $title;
                    $this->twice = $title;
                    if ($title === '') { $this->twice = 'Untitled'; }
                    $this->count = 0;
                    $this->pair = $rows;
                    $this->items = $rows;
                    $this->items['title'] = $title;
                    $this->rows = $rows;
                    $this->shared = $rows;
                    $this->cached = null;
                    if ($this->checked = isset($rows[0])) { $this->checked = $title !== ''; }
                }
                public function sort(): void { sort($this->sorted); $this->count++; }
                public function withCopy(string $text): self { $copy = clone $this; $copy->copied = $text; return $copy; }
                public function swap(array $pairs): void { [$this->pair] = $pairs; }
                public function trimRows(): void { foreach ($this->rows as &$row) { $row = trim($row); } }
                public function share(): array { $shared = &$this->shared; return $shared; }
                public function read(): string { return $this->cached ??= $this->title . $this->format; }
            }
            PHP;

        // A loop can repeat its write. Seventy loops inside each other repeat it more often than an integer can count.
        $loops = "<?php\nfinal class Loops {\n    private int \$total;\n    public function __construct(array \$rows) { "
            . str_repeat('foreach ($rows as $row) { ', 70) . '$this->total = 1;' . str_repeat(' }', 71) . "\n}\n";

        self::assertSame(['private string $title;', 'private string $format;'], $this->reportedLines(ReadonlyPropertyCandidateRule::ID, ['Loops.php' => $loops, 'Report.php' => $source]));
        self::assertSame([], $this->reportedLines(ReadonlyPropertyCandidateRule::ID, ['composer.json' => '{"require": {"php": "^7.4 || ^8.0"}}']));
    }

    /**
     * PHPUnit 9 has no attributes, and a test that supports several versions already carries both forms.
     *
     * @return void - Expects the annotation-only test, and only once the project requires PHPUnit 10.
     */
    public function testProviderAttributesNeedPhpUnitTen(): void
    {
        $source = <<<'PHP'
            <?php
            class OrderTest extends \PHPUnit\Framework\TestCase {
                /** @dataProvider rows */
                public function testTotal($row) { self::assertSame(1, $row); }
                /** @dataProvider rows */
                #[DataProvider('rows')]
                public function testBothForms($row) { self::assertSame(1, $row); }
            }
            PHP;
        $manifest = '{"require-dev": {"phpunit/phpunit": "%s"}}';

        self::assertSame([], $this->reportedLines(DataProviderAnnotationRule::ID, ['OrderTest.php' => $source, 'composer.json' => sprintf($manifest, '^9.6 || ^10.5')]));
        self::assertSame(['public function testTotal($row) { self::assertSame(1, $row); }'], $this->reportedLines(DataProviderAnnotationRule::ID, ['composer.json' => sprintf($manifest, '^10.5')]));
    }

    /**
     * PHPUnit 9 fails on deprecations through a setting that PHPUnit 10 ignores.
     *
     * @return void - Expects a finding only after the project moves to PHPUnit 10 and keeps the old setting.
     */
    public function testDeprecationsCanFailThroughTheOlderSetting(): void
    {
        $files = [
            'tests/OrderTest.php' => "<?php\n",
            'phpunit.xml'         => '<phpunit convertDeprecationsToExceptions="true"/>',
            'composer.json'       => '{"require-dev": {"phpunit/phpunit": "^9.6"}}',
        ];

        self::assertSame([], $this->reportedLines(PhpUnitDeprecationsNotFatalRule::ID, $files));
        self::assertCount(1, $this->reportedLines(PhpUnitDeprecationsNotFatalRule::ID, ['composer.json' => '{"require-dev": {"phpunit/phpunit": "^10.5"}}']));
    }

    /**
     * State cannot leak from a test that restores it in `finally` or that PHPUnit isolates.
     *
     * @return void - Expects changes that a failing assertion would leave behind.
     */
    public function testGlobalStateThatIsAlwaysRestoredCannotLeak(): void
    {
        $reported = $this->reportedLines(GlobalStateMutationRule::ID, ['EnvTest.php' => <<<'PHP'
            <?php
            class EnvTest extends \PHPUnit\Framework\TestCase {
                public function testRestoredKey() {
                    try { $_SERVER['HOST'] = 'a'; putenv('MODE=x'); self::assertTrue(run()); } finally { unset($_SERVER['HOST']); putenv('MODE'); }
                }
                public function testRestoredArray() {
                    $old = $_ENV;
                    try { $_ENV['HOST'] = 'b'; ini_set('precision', '3'); self::assertTrue(run()); } finally { $_ENV = $old; ini_restore('precision'); }
                }
                public function testAdjacentIniRestore() {
                    ini_set('precision', '2');
                    try { self::assertTrue(run()); } finally { ini_restore('precision'); }
                }
                public function testGapBeforeIniRestore() {
                    ini_set('precision', '7');
                    self::assertTrue(run());
                    try { self::assertTrue(run()); } finally { ini_restore('precision'); }
                }
                #[RunInSeparateProcess]
                public function testOwnProcess() { putenv('MODE=y'); self::assertTrue(run()); }
                /** @backupGlobals enabled */
                public function testBackedUp() {
                    $_GET['page'] = '2';
                    ini_set('precision', '4');
                    self::assertTrue(run());
                }
                public function testRestoredTooLate() {
                    $_POST['page'] = '3';
                    self::assertTrue(run());
                    unset($_POST['page']);
                }
                public function testDifferentIniKey() {
                    try {
                        ini_set('precision', '5');
                    } finally { ini_restore('display_errors'); }
                }
                public function testDifferentArrayKey() {
                    try {
                        $_ENV['MODE'] = 'test';
                    } finally { unset($_ENV['OTHER']); }
                }
                public function testWriteAfterCleanup() {
                    try { self::assertTrue(run()); } finally { putenv('MODE'); }
                    putenv('MODE=late');
                }
                public function testWriteInsideCleanup() {
                    try { self::assertTrue(run()); } finally {
                        ini_restore('precision');
                        ini_set('precision', '8');
                    }
                }
                public function testCallableChangesNothing() {
                    $setter = putenv(...);
                    $precision = ini_set('precision', ?);
                    try { self::assertTrue(run($setter, $precision)); } finally { putenv(...); }
                }
            }
            PHP]);

        self::assertSame(["ini_set('precision', '7');", "ini_set('precision', '4');", "\$_POST['page'] = '3';", "ini_set('precision', '5');", "\$_ENV['MODE'] = 'test';", "putenv('MODE=late');", "ini_set('precision', '8');"], $reported);
    }

    /**
     * The project can back up the superglobals for every test, and a class can opt out of that again.
     *
     * @return void - Expects only the class without a backup.
     */
    public function testAClassCanSwitchTheSuperglobalBackupOff(): void
    {
        $reported = $this->reportedLines(GlobalStateMutationRule::ID, [
            'phpunit.xml'     => '<phpunit backupGlobals="true"/>',
            'PageTest.php'    => "<?php\nclass PageTest extends \\PHPUnit\\Framework\\TestCase {\n    public function testPage() { \$_GET['page'] = '1'; self::assertTrue(run()); }\n}\n",
            'SessionTest.php' => "<?php\n#[BackupGlobals(false)]\nclass SessionTest extends \\PHPUnit\\Framework\\TestCase {\n    public function testUser() { \$_GET['user'] = '1'; self::assertTrue(run()); }\n}\n",
        ]);

        self::assertSame(["public function testUser() { \$_GET['user'] = '1'; self::assertTrue(run()); }"], $reported);
    }

    /**
     * A number can name a version, an encoding or a status code. `Test` can be the noun the test is about. A series can start with `01`.
     *
     * @return void - Expects names whose ending only counts, points to a ticket, or says nothing.
     */
    public function testNameEndingsThatCarryMeaningAreInformative(): void
    {
        $source = "<?php\nclass NameTest extends \\PHPUnit\\Framework\\TestCase {\n";
        foreach (['DecodesUtf8', 'AcceptsIpV4', 'AcceptsIpV6', 'StopsAfterFailedTest', 'Parse', 'Parse2', 'Parse3', 'Total01', 'Total02', 'Issue1234', 'PhpBug77007', 'KeepsOrderIssue9333', 'LoginWorks'] as $name) {
            $source .= "    public function test{$name}() { self::assertTrue(run()); }\n";
        }
        $reported = $this->reportedLines(TestNamingConsistencyRule::ID, ['NameTest.php' => $source . "}\n"]);

        self::assertSame(['Parse2', 'Parse3', 'Total01', 'Total02', 'Issue1234', 'PhpBug77007', 'LoginWorks'], preg_replace('/^public function test(\w+).*$/', '$1', $reported));
    }

    /**
     * PHPUnit runs public methods only, and it has two newer ways to check an exception's message.
     *
     * @return void - Expects the bare type check and the public test's vague title.
     */
    public function testOnlyRunnableTestsAndUncheckedMessagesAreReported(): void
    {
        $files = ['OrderTest.php' => <<<'PHP'
            <?php
            class OrderTest extends \PHPUnit\Framework\TestCase {
                public function testMessage() { $this->expectException(E::class); $this->expectExceptionMessageIs('Empty order'); run(); }
                public function testType() { $this->expectException(E::class); run(); }
                private function tester() { return new Tester(); }
                public function testEr() { self::assertTrue(run()); }
            }
            PHP];

        self::assertSame(['public function testType() { $this->expectException(E::class); run(); }'], $this->reportedLines(ExceptionTypeOnlyRule::ID, $files));
        self::assertNotContains('private function tester() { return new Tester(); }', $this->reportedLines(TestdoxReadabilityRule::ID, []));
    }

    /**
     * A subclass fills an abstract provider, and PHPUnit itself reports a provider that throws.
     *
     * @return void - Expects only the test whose provider silently has no rows.
     */
    public function testProvidersThatMayBeEmptyOnPurposeAreNotEmpty(): void
    {
        self::assertSame(['public function testNothing($row) { self::assertTrue($row); }'], $this->reportedLines(EmptyDataProviderRule::ID, ['RowsTestCase.php' => <<<'PHP'
            <?php
            abstract class RowsTestCase extends \PHPUnit\Framework\TestCase {
                #[DataProvider('inherited')]
                public function testInherited($row) { self::assertTrue($row); }
                #[DataProvider('broken')]
                public function testBroken($row) { self::assertTrue($row); }
                #[DataProvider('none', skipWhenEmpty: true)]
                public function testOptional($row) { self::assertTrue($row); }
                #[DataProvider('none', true, true)]
                public function testOptionalPositional($row) { self::assertTrue($row); }
                #[DataProvider(skipWhenEmpty: false, methodName: 'nothing')]
                public function testNothing($row) { self::assertTrue($row); }
                abstract public static function inherited(): iterable;
                public static function broken(): array { throw new \LogicException('No rows on this platform.'); }
                public static function none(): array { return []; }
                public static function nothing(): array { return []; }
            }
            PHP]));
    }

    /**
     * Binding a closure opens private members only when it names another class as the scope.
     *
     * @return void - Expects the two bindings that enter Order.
     */
    public function testClosuresBoundWithinTheTestReachNothingPrivate(): void
    {
        $reported = $this->reportedLines(PrivateReflectionRule::ID, ['BindTest.php' => <<<'PHP'
            <?php
            class BindTest extends \PHPUnit\Framework\TestCase {
                public function testThis() { $run = (function () { return 1; })->bindTo($this); self::assertSame(1, $run()); }
                public function testOwnScope() { $run = \Closure::bind(fn () => 1, $this, self::class); self::assertSame(1, $run()); }
                public function testUnbound() { $run = (fn () => 1)->bindTo(null, null); self::assertSame(1, $run()); }
                public function testMethod() { $run = (fn () => $this->total)->bindTo(new Order(), Order::class); self::assertSame(1, $run()); }
                public function testStatic() { $run = \Closure::bind(fn () => $this->total, $order, $order); self::assertSame(1, $run()); }
            }
            PHP]);

        self::assertSame(['testMethod', 'testStatic'], preg_replace('/^public function (\w+).*$/', '$1', $reported));
    }

    /**
     * An object built without its constructor shows the test nothing hidden. Reading a private property does.
     *
     * @return void - Expects only the read.
     */
    public function testSkippingAConstructorReachesNothingPrivate(): void
    {
        $reported = $this->reportedLines(PrivateReflectionRule::ID, ['OrderTest.php' => <<<'PHP'
            <?php
            class OrderTest extends \PHPUnit\Framework\TestCase {
                public function testBuilds() { $order = (new \ReflectionClass(Order::class))->newInstanceWithoutConstructor(); self::assertSame(0, $order->total()); }
                public function testReads() { $total = (new \ReflectionProperty(Order::class, 'total'))->getValue(order()); self::assertSame(0, $total); }
            }
            PHP]);

        self::assertSame(['testReads'], preg_replace('/^public function (\w+).*$/', '$1', $reported));
    }

    /**
     * `isset($error)` asks whether the catch ran. What the code behind it does with the exception decides.
     *
     * @return void - Expects the failure that is noticed but never read, and the one that is dropped.
     */
    public function testAnExceptionReadBehindIssetIsHandled(): void
    {
        self::assertSame(['try { save(); } catch (B $b) {}', 'try { save(); } catch (C $c) {}'], $this->reportedLines(SilentCatchRule::ID, ['cache.php' => <<<'PHP'
            <?php
            try { save(); } catch (A $a) {}
            if (isset($a) && !$a instanceof Skipped) { report($a); }
            try { save(); } catch (B $b) {}
            if (isset($b)) { $hasFailed = true; }
            try { save(); } catch (C $c) {}
            if (isset($c)) { $c = null; }
            PHP]));
    }

    /**
     * `@` keeps a deprecation notice off the page while error handlers still receive it. On other calls it hides a failure.
     *
     * @return void - Expects the suppressed warning and the suppressed file call.
     */
    public function testAnnouncedDeprecationsHideNoFailure(): void
    {
        self::assertSame(["@trigger_error('Disk full', E_USER_WARNING);", '@unlink($path);'], $this->reportedLines(ErrorSuppressionRule::ID, ['notices.php' => <<<'PHP'
            <?php
            @trigger_error('Use Order::total()', \E_USER_DEPRECATED);
            @trigger_error('Disk full', E_USER_WARNING);
            @unlink($path);
            PHP]));
    }

    /**
     * A comment at the end of a constant's own line explains it, even with one word that the name does not hold.
     *
     * @return void - Expects the constant whose comment repeats its name, the one with a note to a tool, and the one without a comment.
     */
    public function testConstantsCanBeExplainedOnTheirOwnLine(): void
    {
        self::assertSame(['const STATUS_ACTIVE = 1; // active', 'const CODE = 3; // phpcs:ignore Generic.NamingConventions', 'const RETRIES = 4; // TODO', 'const LIMIT = 5;'], $this->reportedLines(MissingConstantPhpdocRule::ID, ['Retry.php' => <<<'PHP'
            <?php
            class Retry {
                const LOCALE = 'ru_RU'; // Russian

                const DELAY = 60; // Seconds between two attempts

                const STATUS_ACTIVE = 1; // active

                const CODE = 3; // phpcs:ignore Generic.NamingConventions

                const RETRIES = 4; // TODO

                const LIMIT = 5;
            }
            PHP]));
    }

    /**
     * A comment where the pattern is written explains it for every call that uses it.
     *
     * @return void - Expects the constant without a comment, the variable whose last assignment has none, and names explained only elsewhere.
     */
    public function testPatternsCanBeExplainedWhereTheyAreWritten(): void
    {
        $expected = [
            'return preg_match(self::WORD, $path) === 1;',
            'return preg_match($pattern, $path) === 1;',
            'return preg_match(Other::NUMBER, $path) === 1;',
            'return $clean($path) . preg_match($mark, $path);',
            'return preg_match(self::NUMBER, $path) > 0;',
        ];

        self::assertSame($expected, $this->reportedLines(RegexCommentRule::ID, ['Route.php' => <<<'PHP'
            <?php
            class Route {
                /** Finds a number between two slashes. */
                const NUMBER = '~/\d+/~';

                const WORD = '~/[a-z]+/~';

                function number($path) {
                    return preg_match(self::NUMBER, $path) === 1;
                }
                function word($path) {
                    return preg_match(self::WORD, $path) === 1;
                }
                function extension($path) {
                    // A dot and the letters after it.
                    $pattern = '~\.(\w+)$~';
                    $isLocal = str_starts_with($path, '/');
                    return $isLocal && preg_match($pattern, $path) === 1;
                }
                function scheme($path) {
                    // Only web addresses.
                    $pattern = '~^https?://~';
                    $pattern = '~^\w+://~';
                    return preg_match($pattern, $path) === 1;
                }
                function other($path) {
                    return preg_match(Other::NUMBER, $path) === 1;
                }
                function marked($path) {
                    $clean = function ($path) {
                        // A trailing mark.
                        $mark = '~!$~';
                        return rtrim($path, $mark);
                    };
                    return $clean($path) . preg_match($mark, $path);
                }
            }
            class Page {
                const NUMBER = '~\d+$~';

                function isNumbered($path) {
                    return preg_match(self::NUMBER, $path) > 0;
                }
            }
            PHP]));
    }

    /**
     * A generic word is clear when the code beside it says what it belongs to, or when an interface chose it.
     *
     * @return void - Expects the names that nothing around them explains, first in Store.php and then in Writer.php.
     */
    public function testGenericWordsAreClearBesideWhatTheyBelongTo(): void
    {
        $reported = $this->reportedLines(IdentifierQualityRule::ID, [
            'composer.json'  => '{"autoload": {"psr-4": {"App\\\\": "src/"}}}',
            'src/Writer.php' => "<?php\nnamespace App;\ninterface Writer {\n    public function write(string \$data): void;\n}\n",
            'src/Store.php'  => <<<'PHP'
                <?php
                namespace App;
                class Store implements Writer {
                    private string $value;
                    private array $data;
                    public function __construct(array $data, public LogEntry $entry) { $this->data = $data; }
                    public function value(): string { return $this->value; }
                    public function set(string $name, string $value): void { $this->data[$name] = $value; }
                    public function lock(Writer $writer, string $value): void { $writer->write($value); }
                    public function addItem(string $item): void { $this->data[] = $item; }
                    public function write(string $data): void { echo $data; }
                    public function size(\SplFileInfo $info): int { return $info->getSize(); }
                    public function each(callable $run): void { $run(function ($value, $key) { return $key . $value; }, fn (Options $options, $value) => trim($value)); }
                    public function pairs(array $headers): void {
                        foreach ($headers as $name => $value) { echo $name; echo ': '; echo $value; echo "\r\n"; }
                    }
                    public function lines(array $headers): void {
                        foreach ($headers as $value) { echo '-'; echo ' '; echo $value; echo "\n"; }
                    }
                    public function send(string $value): void { echo $value; }
                    public function process(string $type, array $data): void { echo $type, count($data); }
                    private function store(string $data): void { echo $data; }
                }
                PHP,
        ]);

        self::assertSame([
            'private array $data;',
            'public function lock(Writer $writer, string $value): void { $writer->write($value); }',
            'foreach ($headers as $value) { echo \'-\'; echo \' \'; echo $value; echo "\n"; }',
            'public function send(string $value): void { echo $value; }',
            'public function process(string $type, array $data): void { echo $type, count($data); }',
            'private function store(string $data): void { echo $data; }',
            'public function write(string $data): void;',
        ], $reported);
    }

    /**
     * Names from before namespaces spell out their folders. The last part still has to match the file.
     *
     * @return void - Expects the class whose file has another name.
     */
    public function testFolderPrefixesDoNotMakeAClassNameWrong(): void
    {
        self::assertSame(['class Cache_Driver_File {}'], $this->reportedLines(ClassFileMismatchRule::ID, [
            'Cache/Driver/Redis.php' => "<?php\nclass Cache_Driver_Redis {}\n",
            'Cache/Driver/Local.php' => "<?php\nclass Cache_Driver_File {}\n",
        ]));
    }

    /**
     * One disabled block needs one decision, however many comments it takes.
     * Code below a sentence is an example when the block is laid out like a docblock, with an empty line between the two.
     *
     * @return void - Expects the first line of the block, the line after live code, and the blocks without a sentence, an empty line or stars.
     */
    public function testADisabledBlockIsReportedOnce(): void
    {
        $expected = ['// $total = $order->total();', '// $order->close($total);', '/* $order->close();', '/* Close it once it is paid.', '/* Closing first loses it:'];
        self::assertSame($expected, $this->reportedLines(CommentedOutCodeRule::ID, ['order.php' => <<<'PHP'
            <?php
            // $total = $order->total();
            // $order->pay($total);

            // $order->ship($total);
            save($order);
            // $order->close($total);
            save($order);
            /*
             * Closing first would lose the total, so do not write:
             *
             * $order->close();
             * $total = $order->total();
             */
            save($order);
            /* $order->close();
             *
             * $total = $order->total();
             */
            save($order);
            /* Close it once it is paid.
             * $order->close();
             * $total = $order->total();
             */
            save($order);
            /* Closing first loses it:

            $order->close();
            $total = $order->total(); */
            PHP]));
    }

    /**
     * Keeping a constructor or `__clone()` private is the work that its empty body does.
     *
     * @return void - Expects the public methods without a body.
     */
    public function testPrivateGuardsAreNotUnfinished(): void
    {
        self::assertSame(['public function __clone() {}', 'private function flush() {}'], $this->reportedLines(EmptyMethodRule::ID, ['Units.php' => <<<'PHP'
            <?php
            class Units {
                private function __construct() {}
                public function __clone() {}
                private function flush() {}
            }
            PHP]));
    }

    /**
     * PHP ignores letter case in class names, a `goto` label can be reached from above a return, and a `yield` makes a generator even if it never runs.
     * An import is not used by a function of the same name or by a name written out in full.
     * A template runs in the method that includes it, so it can read that class's private constants.
     *
     * @return void - Expects the imports nothing goes through, the statement nothing reaches and the constant of a class that only loads a library.
     */
    public function testCodeThatPhpStillUsesIsNotWaste(): void
    {
        $files = ['Import.php' => <<<'PHP'
            <?php
            use Shop\OrderTotal;
            use Shop\Customer;
            use Shop\Str;
            use Shop\Invoice;
            function none(): iterable { return; yield \Shop\Invoice::class; }
            function total(bool $retry): int {
                if ($retry) { goto again; }
                str('a function, not the class');
                return new ordertotal();
                again:
                return 1;
                return 2;
            }
            PHP, 'Page.php' => <<<'PHP'
            <?php
            class Page {
                private const TITLE = 'Orders';
                public function show() { include __DIR__ . '/page.phtml'; }
            }
            class Report {
                private const LIMIT = 5;
                public function boot() { require_once __DIR__ . '/library.php'; }
            }
            PHP];

        self::assertSame(['use Shop\Customer;', 'use Shop\Str;', 'use Shop\Invoice;'], $this->reportedLines(UnusedImportRule::ID, $files));
        self::assertSame(['return 2;'], $this->reportedLines(UnreachableCodeRule::ID, []));
        self::assertSame(['private const LIMIT = 5;'], $this->reportedLines(UnusedPrivateConstantRule::ID, []));
    }

    /**
     * A README file counts under any usual name, and `xxx` in an address is a placeholder.
     *
     * @return void - Expects a finding for real markers and for a project that only has a folder called `readme`.
     */
    public function testReadmeNamesAndPlaceholdersAreRecognised(): void
    {
        $files = [
            'hosts.php' => "<?php\n" . str_repeat("// xxx.xxx.xxx.xxx or XXX-XXX\n", 6),
            'todos.php' => "<?php\n" . str_repeat("// XXX: check the limit, todo\n", 6),
            'readme/start.txt' => "Shop\n",
        ];

        self::assertSame(['// XXX: check the limit, todo'], $this->reportedLines(TodoDensityRule::ID, $files));
        self::assertCount(1, $this->reportedLines(MissingReadmeRule::ID, []));
        self::assertSame([], $this->reportedLines(MissingReadmeRule::ID, ['readme.rst' => "Shop\n"]));
    }

    /**
     * One docblock above a file's only class settles the file as well. Several classes, or one inside an `if`, leave the file its own finding.
     *
     * @return void - Expects the first line of every file that is still reported.
     */
    public function testAFileAndItsOnlyClassAskOnce(): void
    {
        $reported = $this->reportedLines(MissingFilePhpdocRule::ID, [
            'Guarded.php'   => "<?php if (!class_exists('Guarded')) {\n    class Guarded {}\n}\n",
            'Order.php'     => "<?php namespace App;\nfinal class Order { public function guest() { return new class {}; } }\n",
            'Pair.php'      => "<?php interface Left {}\ninterface Right {}\n",
            'Polyfill.php'  => "<?php class Polyfill {}\nif (PHP_VERSION_ID < 80500) {\n    class Fallback {}\n}\n",
            'functions.php' => "<?php function total() {}\n",
        ]);

        self::assertSame(["<?php if (!class_exists('Guarded')) {", '<?php interface Left {}', '<?php class Polyfill {}', '<?php function total() {}'], $reported);

        // Splitting the long anonymous class does not settle the file, because it is not the class the file declares.
        $body = str_repeat("    public \$row = 1;\n", 1_001);
        self::assertSame(['<?php class Handler {}'], $this->reportedLines(FileLengthRule::ID, [
            'Handler.php' => "<?php class Handler {}\nreturn new class {\n{$body}};\n",
            'Rows.php'    => "<?php class Rows {\n{$body}}\n",
        ]));
    }

    /**
     * Writes files into the project, scans all of it and returns the source lines that one rule reports.
     *
     * @param string                $ruleId - Rule whose findings are kept.
     * @param array<string, string> $files  - Contents by project path, added to the files already written by the test.
     *
     * @return list<string> - Trimmed source lines in path and line order; empty when the rule reports nothing.
     */
    private function reportedLines(string $ruleId, array $files): array
    {
        foreach ($files as $name => $contents) {
            $path = $this->project . '/' . $name;
            self::assertTrue(is_dir(dirname($path)) || mkdir(dirname($path), 0777, true));
            self::assertNotFalse(file_put_contents($path, $contents));
        }

        $units = [];
        foreach ($this->projectEntries() as $entry) {
            $displayPath = substr($entry->getPathname(), strlen($this->project) + 1);
            if ($entry->getExtension() === 'php') {
                $units[$displayPath] = (new PhpFileParser())->parse(new SourceFile($entry->getPathname(), $displayPath));
            }
        }
        ksort($units);

        $registry = RuleRegistry::defaults();
        $findings = $registry->analyse(array_values($units), new RuleContext($this->project, AnalysisConfig::fromRegistry($registry)));
        $lines    = [];
        foreach ($findings as $finding) {
            if ($finding->ruleId === $ruleId) {
                $path    = $this->project . '/' . $finding->filePath;
                $source  = is_file($path) ? file($path) ?: [] : [];
                $lines[] = trim($source[max(0, (int)$finding->line - 1)] ?? '');
            }
        }

        return $lines;
    }

    /**
     * Lists everything in the project, children before their folder.
     *
     * @return list<SplFileInfo> - Files and folders below the project root.
     */
    private function projectEntries(): array
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->project, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        return array_values(array_filter(iterator_to_array($entries), static fn (mixed $entry): bool => $entry instanceof SplFileInfo));
    }
}

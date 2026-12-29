<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Source;

use GruffPhp\Engine\Project\ComposerRequirements;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks which PHP version a project's composer.json still allows, because rules hold back advice that version cannot follow.
 */
final class ComposerRequirementsTest extends TestCase
{
    /**
     * Throwaway directory that holds composer.json.
     */
    private string $project = '';

    /**
     * Create the project directory.
     *
     * @return void - Leaves an empty directory.
     */
    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/gruff-composer-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->project));
    }

    /**
     * Remove the project directory.
     *
     * @return void - Deletes the manifest when a test wrote one.
     */
    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->project . '/*') ?: []);
        rmdir($this->project);
    }

    /**
     * List constraint styles with the oldest version each one allows.
     *
     * @return array<string, array{string, float|null}> - Constraint and expected version by case label.
     */
    public static function constraints(): array
    {
        return [
            'caret alternatives take the oldest'  => ['^8.1 || ^7.4', 7.4],
            'single pipe and tilde'               => ['~7.4.0|~8.5.0', 7.4],
            'upper limits do not lower the bound' => ['>=8.2 <8.6 !=8.3.1', 8.2],
            'hyphen range'                        => ['8.1 - 8.4', 8.1],
            'major version only'                  => ['>=8', 8.0],
            'any version'                         => ['*', null],
            'upper limit without a start'         => ['<9', null],
        ];
    }

    /**
     * Verify the oldest allowed version for one constraint style.
     *
     * @param string     $constraint - PHP requirement written to composer.json.
     * @param float|null $expected   - Oldest version, or null when the constraint has no start.
     *
     * @return void - Asserts the parsed version.
     */
    #[DataProvider('constraints')]
    public function testOldestAllowedVersion(string $constraint, ?float $expected): void
    {
        file_put_contents($this->project . '/composer.json', json_encode(['require' => ['php' => $constraint]], JSON_THROW_ON_ERROR));

        self::assertSame($expected, (new ComposerRequirements())->lowestVersion($this->project, 'php'));
    }

    /**
     * Verify that a missing or broken manifest states no version instead of stopping the scan.
     *
     * @return void - Asserts null before and after writing an unreadable manifest.
     */
    public function testAnUnreadableManifestStatesNoVersion(): void
    {
        self::assertNull((new ComposerRequirements())->lowestVersion($this->project, 'php'));

        file_put_contents($this->project . '/composer.json', '{"require": ');

        self::assertNull((new ComposerRequirements())->lowestVersion($this->project, 'php'));
    }
}

<?php

declare(strict_types=1);

namespace GruffPhp\Tests\Rule\Security;

use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Results\Finding\Finding;
use GruffPhp\Engine\Parser\PhpFileParser;
use GruffPhp\Rules\Contracts\RuleContext;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Rules\Security\DependencyComposerScriptRule;
use GruffPhp\Engine\Source\SourceFile;
use PHPUnit\Framework\TestCase;

/**
 * Covers install-time script warnings when Gruff PHP scans a Composer manifest.
 */
final class DependencyComposerRulesTest extends TestCase
{
    /** Project root used to resolve fixtures. */
    private const PROJECT_ROOT = __DIR__ . '/../../..';

    /** Display path of the risky manifest fixture (basename must be composer.json). */
    private const RISKY_FIXTURE = 'tests/Fixtures/Security/ComposerDependency/composer.json';

    /** Display path of the safe manifest fixture. */
    private const CLEAN_FIXTURE = 'tests/Fixtures/Security/ComposerDependencyClean/composer.json';

    /**
     * Verify only the install-time event is reported, excluding custom build and lint events.
     *
     * @return void - Asserts one finding for post-install-cmd and none for build or lint.
     */
    public function testInstallTimeShellScriptDetected(): void
    {
        $findings = $this->scriptFindings(self::RISKY_FIXTURE);

        self::assertCount(1, $findings);

        $events = array_map(static fn(Finding $finding): mixed => $finding->metadata['event'] ?? null, $findings);
        self::assertContains('post-install-cmd', $events);
        self::assertNotContains('build', $events);
        self::assertNotContains('lint', $events);
    }

    /**
     * Verify the script rule stays silent for the clean fixture.
     *
     * @return void - Asserts no script finding for the clean fixture.
     */
    public function testSafeManifestProducesNoFindings(): void
    {
        self::assertSame([], $this->scriptFindings(self::CLEAN_FIXTURE));
    }

    /**
     * Verify the rules ignore files that are not a Composer manifest.
     *
     * @return void - Asserts no Composer dependency findings when the fixture display path is not a manifest.
     */
    public function testNonManifestPathIsIgnored(): void
    {
        $unit     = (new PhpFileParser())->parse(new SourceFile(
                                                     self::PROJECT_ROOT . '/' . self::RISKY_FIXTURE,
                                                     'tests/Fixtures/Security/ComposerDependency/not-a-manifest.json',
                                                     SourceFile::TYPE_TEXT,
                                                 ));
        $registry = RuleRegistry::defaults();
        $findings = $registry->analyse([$unit], new RuleContext(self::PROJECT_ROOT, AnalysisConfig::fromRegistry($registry)));

        $dependencyFindings = array_values(array_filter(
                                               $findings,
                                               static fn(Finding $finding): bool => str_starts_with(
                                                   $finding->ruleId,
                                                   'security.dependency-composer-',
                                               ),
                                           ));

        self::assertSame([], $dependencyFindings);
    }

    /**
     * Analyse a manifest fixture and return its install-time script findings.
     *
     * @param string $displayPath - Fixture display path (basename decides manifest detection).
     *
     * @return list<Finding> - Install-time script findings from the manifest.
     */
    private function scriptFindings(string $displayPath): array
    {
        $unit     = (new PhpFileParser())->parse(new SourceFile(
                                                     self::PROJECT_ROOT . '/' . $displayPath,
                                                     $displayPath,
                                                     SourceFile::TYPE_TEXT,
                                                 ));
        $registry = RuleRegistry::defaults();
        $findings = $registry->analyse([$unit], new RuleContext(self::PROJECT_ROOT, AnalysisConfig::fromRegistry($registry)));

        return array_values(array_filter($findings, static fn(Finding $finding): bool => $finding->ruleId === DependencyComposerScriptRule::ID));
    }
}

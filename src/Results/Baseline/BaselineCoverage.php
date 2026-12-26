<?php

declare(strict_types=1);

namespace GruffPhp\Results\Baseline;

use Closure;
use GruffPhp\Engine\Analysis\RunDiagnostic;
use GruffPhp\Engine\Config\AnalysisConfig;
use GruffPhp\Engine\Config\ConfigException;
use GruffPhp\Engine\Config\ConfigLoader;
use GruffPhp\Engine\Source\SourceDiscoveryResult;
use GruffPhp\Rules\RuleRegistry;
use GruffPhp\Support\PathHelper;

/**
 * Check a proposed baseline against the reviews it would remove.
 * Refuse the save when the selected files and rules cannot account for a decrease.
 */
final readonly class BaselineCoverage
{
    /**
     * Keep the selected files and rules from the run that produced this replacement.
     *
     * @param string                                $root        - Scanned project root.
     * @param AnalysisConfig                        $config      - Effective rule selection.
     * @param RuleRegistry                          $registry    - Installed rules.
     * @param SourceDiscoveryResult                 $discovery   - Selected and ignored paths.
     * @param list<RunDiagnostic>                   $diagnostics - Includes deep analysis limits by file.
     * @param bool                                  $override    - The user supplied --config or --no-config.
     * @param bool                                  $filtered    - The user chose a profile or rules.
     * @param Closure(AnalysisConfig): BaselineData $normalScan  - Recheck lost counts with the project thresholds.
     */
    public function __construct(
        private string $root,
        private AnalysisConfig $config,
        private RuleRegistry $registry,
        private SourceDiscoveryResult $discovery,
        private array $diagnostics,
        private bool $override,
        private bool $filtered,
        private Closure $normalScan,
    ) {
    }

    /**
     * Compare accepted counts per identity before touching the destination.
     *
     * @param BaselineData $previous - Reviews stored on disk.
     * @param BaselineData $next     - Proposed replacement.
     * @return void
     * @throws BaselineException When a loss has not been checked.
     */
    public function check(BaselineData $previous, BaselineData $next): void
    {
        $replacement = $next->byIdentity();
        $lost        = [];
        foreach ($previous->entries as $entry) {
            $decrease = $entry->count - ($replacement[$entry->identity]->count ?? 0);
            if ($decrease > 0) {
                $lost[] = [$entry, $decrease];
            }
        }
        if ($lost === []) {
            return;
        }

        try {
            $normal = $this->override || $this->filtered
                ? (new ConfigLoader($this->root))->load(null, $this->registry)
                : $this->config;
        } catch (ConfigException $error) {
            throw new BaselineException('Cannot verify reviews with the project configuration.', previous: $error);
        }
        $projectEntries = $this->override ? ($this->normalScan)($normal)->byIdentity() : [];
        $scanned        = array_fill_keys(array_column($this->discovery->files, 'displayPath'), true);
        foreach ($this->diagnostics as $diagnostic) {
            if ($diagnostic->type === 'bounded-deep-scan') {
                unset($scanned[$diagnostic->filePath ?? $diagnostic->path ?? '']);
            }
        }

        $unchecked = 0;
        foreach ($lost as [$entry, $decrease]) {
            if ($this->unchecked($entry, $normal, isset($scanned[$entry->path]), $next->path)) {
                $unchecked += $decrease;
                continue;
            }
            // Only reviews still reported under project settings and omitted from the replacement need protection here.
            $reported = $projectEntries[$entry->identity]->count ?? 0;
            $unchecked += min($decrease, max(0, $reported - ($replacement[$entry->identity]->count ?? 0)));
        }
        if ($unchecked > 0) {
            throw new BaselineException(sprintf('Refusing to drop %d unchecked reviews from %s. Rerun the full scan or use --force.', $unchecked, $next->path));
        }
    }

    /**
     * A skipped rule protects its review. The project's own exclusions can retire one.
     *
     * @param BaselineEntry  $entry       - A review with fewer occurrences.
     * @param AnalysisConfig $normal      - Project settings before CLI overrides.
     * @param bool           $scanned     - The file received deep analysis.
     * @param string         $destination - Baseline path being replaced.
     * @return bool - Whether coverage was insufficient.
     */
    private function unchecked(BaselineEntry $entry, AnalysisConfig $normal, bool $scanned, string $destination): bool
    {
        $id   = $entry->ruleId;
        $path = $entry->path;
        if ($path === '' || $id === '') {
            return true;
        }
        $projectRule = $id === 'docs.missing-readme';
        if (!$projectRule && $this->ancestorCopy($path, $destination)) {
            return true;
        }
        if (!$projectRule && !file_exists(PathHelper::resolveAgainst($this->root, $path))) {
            return false;
        }
        if (!$this->registry->has($id)) {
            return $this->override;
        }
        $rule = $this->registry->get($id)->definition();
        if (!$this->override && (!$normal->ruleSettings($id)->enabled || !$normal->ruleSelection()->allows($rule))) {
            return false;
        }
        if (!$this->override && !$scanned) {
            foreach ($this->discovery->ignoredPaths as $ignored) {
                if ($path === $ignored || str_starts_with($path, rtrim($ignored, '/') . '/')) {
                    return false;
                }
            }
        }

        return (!$projectRule && !$scanned) || !$this->config->ruleSettings($id)->enabled || !$this->config->ruleSelection()->allows($rule);
    }

    /**
     * Check whether a child package is about to discard an enclosing project's review.
     *
     * @param string $path        - Saved project-relative path.
     * @param string $destination - Output path to check against the package root.
     * @return bool - True if an ancestor through the checkout root has the saved path and its file cannot be matched to the scanned file.
     */
    private function ancestorCopy(string $path, string $destination): bool
    {
        if (PathHelper::relativeToRoot(PathHelper::resolveAgainst($this->root, $destination), $this->root) !== null) {
            return false;
        }
        $current   = $this->root . '/' . $path;
        $directory = $this->root;
        while (!file_exists($directory . '/.git') && dirname($directory) !== $directory) {
            $directory = dirname($directory);
            $candidate = $directory . '/' . $path;
            if (file_exists($candidate) && !BaselineStore::sameFile($candidate, $current)) {
                return true;
            }
        }

        return false;
    }
}

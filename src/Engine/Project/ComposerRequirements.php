<?php

declare(strict_types=1);

namespace GruffPhp\Engine\Project;

use GruffPhp\Rules\Security\ComposerManifest;

/**
 * Reads the oldest version of PHP or a package that a project's `composer.json` still allows.
 * Rules use it to hold back advice the project cannot follow, such as `readonly` in a library that supports PHP 7.4.
 */
final class ComposerRequirements
{
    /** @var array<string, array<string, mixed>> - Decoded manifests by project root; empty when the root has no readable manifest. */
    private array $manifests = [];

    /**
     * Returns the lowest version the project allows for one requirement.
     *
     * @param string $projectRoot - Directory that holds composer.json.
     * @param string $package     - Requirement name, such as `php` or `phpunit/phpunit`.
     *
     * @return float|null - Major and minor version, such as 9.6; null when the project states no lower bound.
     */
    public function lowestVersion(string $projectRoot, string $package): ?float
    {
        $manifest = $this->manifests[$projectRoot] ??= ComposerManifest::read($projectRoot . '/' . ComposerManifest::FILENAME);

        foreach (['require', 'require-dev'] as $section) {
            $constraint = is_array($manifest[$section] ?? null) ? $manifest[$section][$package] ?? null : null;
            if (is_string($constraint)) {
                return self::lowerBound($constraint);
            }
        }

        return null;
    }

    /**
     * Finds where a version constraint starts, such as 7.4 for `^7.4 || ^8.0`.
     *
     * @param string $constraint - Composer constraint as written in the manifest.
     *
     * @return float|null - Smallest bound across the alternatives; null when one of them, such as `*`, has no bound.
     */
    private static function lowerBound(string $constraint): ?float
    {
        $bounds = [];

        foreach (preg_split('/\|\|?/', $constraint) ?: [] as $alternative) {
            // `<8.5` and `!=8.3.1` narrow a range without saying where it starts.
            $lowerPart = preg_replace('/(?:<=?|!=)\s*v?[\d.*]+/', '', $alternative) ?? $alternative;
            // The first number left is the start, such as `7.4` in `^7.4.3` or `8` in `>=8`.
            if (preg_match('/\d+(?:\.\d+)?/', $lowerPart, $version) !== 1) {
                return null;
            }
            $bounds[] = (float)$version[0];
        }

        return $bounds === [] ? null : min($bounds);
    }
}

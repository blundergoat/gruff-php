<?php

declare(strict_types=1);

namespace GruffPhp\Results\Mutation;

use GruffPhp\Engine\Analysis\RunDiagnostic;
use GruffPhp\Support\PathHelper;
use GruffPhp\Support\Subprocess;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Resolves and launches Infection for mutation analysis, capturing its exit status and output.
 * Explicit paths are checked directly; bare names prefer the project's vendor/bin before PATH.
 *
 * A tool diagnostic stops the caller from interpreting a previous report as the result of this run.
 */
final readonly class InfectionRunner
{
    /**
     * Runs Infection at most once. A failed launch or wait cannot establish whether Infection rewrote the report.
     *
     * @param string $projectRoot - Working directory and base for relative executable and configuration paths.
     * @param string $binary - Infection executable path or command name.
     * @param string|null $configPath - Explicit config; null uses project infection.json5 when present, otherwise Infection's default.
     * @param string|null $testFrameworkOptions - Options forwarded to the test framework; null or blank forwards none.
     *
     * @return InfectionRunResult - Captured process outcome, or a mutation-tool-error diagnostic if Infection cannot be found or run.
     */
    public function runInfection(
        string $projectRoot,
        string $binary,
        ?string $configPath,
        ?string $testFrameworkOptions = null,
    ): InfectionRunResult {
        // Check before ExecutableFinder can start a shell for a missing command.
        // Infection runs without a timeout, so this check uses the same requirements as the run below.
        $reason = Subprocess::unavailableReason(timed: false);
        if ($reason !== null) {
            return $this->toolError($binary, 'Infection run failed. ' . $reason);
        }

        $resolvedBinary = $this->resolveBinary($projectRoot, $binary);
        if ($resolvedBinary === null) {
            return $this->toolError($binary, sprintf('Infection executable not found: %s', $binary));
        }

        $defaultConfigPath   = 'infection.json5';
        $effectiveConfigPath = $configPath
            // With no explicit config, fall back to a project-local infection.json5 when one exists, else let Infection find its own.
            ?? (is_file(rtrim($projectRoot, '/') . '/' . $defaultConfigPath) ? $defaultConfigPath : null);
        $command = [$resolvedBinary, 'run', '--no-progress', '--log-verbosity=none'];


        if ($effectiveConfigPath !== null) {
            $command[] = '--configuration';
            $command[] = $this->absolutePath($projectRoot, $effectiveConfigPath);
        }


        if ($testFrameworkOptions !== null && trim($testFrameworkOptions) !== '') {
            $command[] = '--test-framework-options=' . $testFrameworkOptions;
        }

        try {
            $process = Subprocess::run($command, $projectRoot, timeout: null);
        } catch (ExceptionInterface $exception) {
            return $this->toolError($binary, 'Infection run failed. ' . $exception->getMessage());
        }

        return new InfectionRunResult(
            // A process that reported no exit code stands in as 2, the same "errored" code used when the binary was missing.
            exitCode:    $process->getExitCode() ?? 2,
            output:      $process->getOutput(),
            errorOutput: $process->getErrorOutput(),
        );
    }

    /**
     * @param string $binary  - Infection command as configured by the caller.
     * @param string $message - Reason the requested run could not complete.
     *
     * @return InfectionRunResult - Failure without usable process output, so mutation analysis stops before reading the report.
     */
    private function toolError(string $binary, string $message): InfectionRunResult
    {
        return new InfectionRunResult(
            exitCode:    2,
            output:      '',
            errorOutput: '',
            diagnostic:  new RunDiagnostic(type: 'mutation-tool-error', message: $message, path: $binary),
        );
    }

    /**
     * Checks an explicit executable path directly, or searches a bare name in vendor/bin and then PATH.
     *
     * @param string $projectRoot - Base for relative executable paths and the project-local vendor/bin lookup.
     * @param string $binary - Executable path when it contains a slash or backslash; otherwise a command name.
     *
     * @return string|null - Resolved executable, or null for an empty name, an unusable explicit path, or a failed search.
     */
    private function resolveBinary(string $projectRoot, string $binary): ?string
    {

        if ($binary === '') {

            return null;
        }


        if (str_contains($binary, '/') || str_contains($binary, '\\')) {
            $candidate = $this->absolutePath($projectRoot, $binary);


            return is_file($candidate) && is_executable($candidate) ? $candidate : null;
        }

        $localBinary = rtrim($projectRoot, '/') . '/vendor/bin/' . $binary;

        // Prefer the project's executable to avoid selecting a different installation from PATH.
        if (is_file($localBinary) && is_executable($localBinary)) {

            return $localBinary;
        }

        $resolved = (new ExecutableFinder())->find($binary);


        return is_string($resolved) ? $resolved : null;
    }

    /**
     * Resolves a path against the project root after normalizing whitespace and separators.
     *
     * @param string $projectRoot - Base directory used for relative or empty paths.
     * @param string $path - Path to resolve; blank selects the normalized project root.
     *
     * @return string - Normalized absolute input or a path joined to the supplied root.
     */
    private function absolutePath(string $projectRoot, string $path): string
    {

        return PathHelper::resolveAgainst($projectRoot, $path);
    }
}

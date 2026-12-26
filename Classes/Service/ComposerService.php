<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Service for executing composer operations
 *
 * Safety measures: always --no-interaction, --no-ansi, dry-run by default.
 */
class ComposerService
{
    private const OPERATION_TIMEOUT = 300; // 5 minutes
    private const INFO_TIMEOUT = 120;

    public function __construct(
        private readonly ProcessRunner $processRunner,
        private readonly ComposerBinaryLocator $composerBinaryLocator,
    ) {}

    /**
     * Get composer version string
     */
    public function getComposerVersion(): string
    {
        $process = $this->processRunner->runComposer(['--version'], self::INFO_TIMEOUT);

        if (!$process->success) {
            return 'Unknown';
        }

        // Parse version from output like "Composer version 2.7.1 2024-02-09 15:26:28"
        $output = trim($process->output);
        if (preg_match('/Composer version ([^\s]+)/', $output, $matches)) {
            return $matches[1];
        }

        return $output;
    }

    /**
     * Get PHP version
     */
    public function getPhpVersion(): string
    {
        return PHP_VERSION;
    }

    /**
     * Check if composer binary is available
     */
    public function isComposerAvailable(): bool
    {
        try {
            $this->composerBinaryLocator->locate();
            return true;
        } catch (ComposerNotFoundException) {
            return false;
        }
    }

    /**
     * Get detailed composer binary information for the UI
     *
     * @return array{
     *     binaryPath: string,
     *     resolutionMethod: string,
     *     version: string,
     *     fullVersionOutput: string,
     *     composerHome: string,
     *     projectPath: string,
     * }
     */
    public function getComposerBinaryInfo(): array
    {
        $binaryPath = $this->composerBinaryLocator->locate();

        return [
            'binaryPath' => $binaryPath,
            'resolutionMethod' => $this->getResolutionMethod($binaryPath),
            'version' => $this->getComposerVersion(),
            'fullVersionOutput' => $this->getFullVersionOutput(),
            'composerHome' => $this->getComposerHome(),
            'projectPath' => Environment::getProjectPath(),
        ];
    }

    /**
     * Run composer diagnostics
     *
     * @return array{
     *     composerJson: bool,
     *     composerJsonValid: bool,
     *     lockFile: bool,
     *     lockFresh: bool,
     *     platform: array<string, string>
     * }
     */
    public function getComposerDiagnostics(): array
    {
        $projectPath = Environment::getProjectPath();

        $diagnostics = [
            'composerJson' => file_exists($projectPath . '/composer.json'),
            'composerJsonValid' => false,
            'lockFile' => file_exists($projectPath . '/composer.lock'),
            'lockFresh' => false,
            'platform' => [],
        ];

        // Fails for an invalid composer.json and for an outdated lock file. Missing
        // data like "name" only matters to packages that get published.
        $process = $this->processRunner->runComposer(
            ['validate', '--no-check-publish', '--no-check-all', '--no-interaction', '--no-ansi'],
            self::INFO_TIMEOUT
        );
        $hasLockErrors = str_contains($process->output . $process->errorOutput, '# Lock file errors');
        $diagnostics['composerJsonValid'] = $process->success || $hasLockErrors;
        $diagnostics['lockFresh'] = $diagnostics['lockFile'] && $process->success;

        // Get platform info
        $process = $this->processRunner->runComposer(['show', '--platform', '--format=json', '--no-interaction', '--no-ansi'], self::INFO_TIMEOUT);

        if ($process->success) {
            $data = json_decode(trim($process->output), true);
            if (is_array($data) && isset($data['installed'])) {
                foreach ($data['installed'] as $pkg) {
                    $name = $pkg['name'] ?? '';
                    $version = $pkg['version'] ?? '';
                    if ($name !== '') {
                        $diagnostics['platform'][$name] = $version;
                    }
                }
            }
        }

        return $diagnostics;
    }

    private function getResolutionMethod(string $binaryPath): string
    {
        $projectPath = Environment::getProjectPath();

        if ($binaryPath === $projectPath . '/composer.phar') {
            return 'Project root (composer.phar)';
        }
        if (str_starts_with($binaryPath, $this->composerBinaryLocator->getBinDir())) {
            return 'Bin directory (composer.phar)';
        }
        return 'System PATH';
    }

    private function getFullVersionOutput(): string
    {
        $process = $this->processRunner->runComposer(['--version'], self::INFO_TIMEOUT);
        return trim($process->output);
    }

    private function getComposerHome(): string
    {
        $envHome = getenv('COMPOSER_HOME');
        if ($envHome !== false) {
            return $envHome;
        }
        return Environment::getVarPath() . '/composer';
    }

    /**
     * Run TYPO3 extension:setup command after package changes
     *
     * This activates newly installed extensions and updates the database schema.
     */
    public function runExtensionSetup(): ComposerResult
    {
        $process = $this->processRunner->runTypo3(['extension:setup'], self::OPERATION_TIMEOUT);

        return ComposerResult::fromProcess($process, 'typo3 extension:setup');
    }

    /**
     * Flush TYPO3 caches after extension changes
     */
    public function flushCache(): ComposerResult
    {
        $process = $this->processRunner->runTypo3(['cache:flush'], self::INFO_TIMEOUT);

        return ComposerResult::fromProcess($process, 'typo3 cache:flush');
    }

    /**
     * Require (install) one or more packages.
     *
     * @param list<string> $packages
     * @param bool $dryRun When true, only simulates the operation
     */
    public function requirePackages(array $packages, bool $dryRun = true): ComposerResult
    {
        return $this->executeComposerCommand(['require', ...$packages], $dryRun);
    }

    /**
     * Update packages together with their full transitive dependency graph.
     *
     * Passes `--with-all-dependencies` so dependencies of dependencies are
     * bumped within their version constraints — matches what users expect
     * when they click "Update" on a single package.
     *
     * @param list<string> $packages
     */
    public function updatePackages(array $packages, bool $dryRun = true): ComposerResult
    {
        return $this->executeComposerCommand(['update', ...$packages, '--with-all-dependencies'], $dryRun);
    }

    /**
     * @param list<string> $packages
     */
    public function removePackages(array $packages, bool $dryRun = true): ComposerResult
    {
        return $this->executeComposerCommand(['remove', ...$packages], $dryRun);
    }

    /**
     * Execute a composer mutation command (require/update/remove) with the
     * standard non-interactive flags.
     *
     * @param list<string> $args Composer subcommand + positional arguments
     */
    private function executeComposerCommand(array $args, bool $dryRun): ComposerResult
    {
        $args[] = '--no-interaction';
        $args[] = '--no-ansi';
        if ($dryRun) {
            $args[] = '--dry-run';
        }

        $process = $this->processRunner->runComposer($args, self::OPERATION_TIMEOUT);

        return ComposerResult::fromProcess($process, $this->buildDisplayCommand($args), $dryRun);
    }

    /**
     * Build a display-friendly command string for the UI
     *
     * @param list<string> $args Composer arguments
     */
    private function buildDisplayCommand(array $args): string
    {
        return 'composer ' . implode(' ', array_map(
            fn(string $arg): string => str_contains($arg, ' ') ? '"' . $arg . '"' : $arg,
            $args
        ));
    }
}

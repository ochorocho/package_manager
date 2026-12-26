<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Cli\CliRunner;
use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Dto\WebLink;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Runs Composer commands and reads the installed packages
 *
 * Safety measures: always --no-interaction, --no-ansi, dry-run by default.
 */
class ComposerService
{
    private const OPERATION_TIMEOUT = 1800; // 30 minutes
    // `composer outdated` queries every package's remote registry. It stays
    // slow even with a warm cache; the frontend calls it via the cached
    // wrapper below instead of on the critical render path.
    private const INFO_TIMEOUT = 120;
    /**
     * How long to keep the `composer outdated` result in the cache frontend
     * (seconds). Orchestrator flushes the tag on every successful
     * require/update/remove, so this is only a safety net against slow
     * revalidation when no writes happen.
     */
    public const COMPOSER_OUTDATED_TTL = 900;
    public const CACHE_TAG_OUTDATED = 'composer_outdated';
    private const TYPO3_PACKAGE_TYPES = ['typo3-cms-extension', 'typo3-cms-framework'];

    public function __construct(
        #[Autowire(service: 'cache.package_manager')]
        private readonly FrontendInterface $cache,
        private readonly CliRunner $cliRunner,
        private readonly ComposerBinaryProvider $binaryProvider,
    ) {}

    /**
     * Get detailed composer binary information for the UI
     *
     * @return array{
     *     binaryPath: string,
     *     resolutionMethod: string,
     *     version: string,
     *     releasedAt: string,
     *     isDownloaded: bool,
     *     fullVersionOutput: string,
     *     composerHome: string,
     *     projectPath: string,
     * }
     */
    public function getComposerBinaryInfo(): array
    {
        $versionOutput = trim($this->runComposer(['--version'], self::INFO_TIMEOUT)->output);
        // "Composer version 2.7.1 2024-02-09 15:26:28"
        $version = preg_match('/Composer version (\S+)/', $versionOutput, $matches) === 1 ? $matches[1] : 'Unknown';

        return [
            'binaryPath' => $this->binaryProvider->getPath(),
            'resolutionMethod' => $this->binaryProvider->getResolutionMethod(),
            'version' => $version,
            'releasedAt' => preg_match('/ (\d{4}-\d{2}-\d{2}) \d{2}:\d{2}/', $versionOutput, $matches) === 1 ? $matches[1] : '',
            'isDownloaded' => $this->binaryProvider->isDownloaded(),
            'fullVersionOutput' => $versionOutput,
            'composerHome' => $this->getComposerHome(),
            'projectPath' => Environment::getProjectPath(),
        ];
    }

    /**
     * Run composer diagnostics
     *
     * @return array{
     *     composerJson: bool,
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
            'lockFile' => file_exists($projectPath . '/composer.lock'),
            'lockFresh' => false,
            'platform' => [],
        ];

        if ($diagnostics['lockFile']) {
            $diagnostics['lockFresh'] = $this->isLockFileFresh();
        }

        // Get platform info
        $cliResult = $this->runComposer(
            ['show', '--platform', '--format=json', '--no-interaction', '--no-ansi'],
            self::INFO_TIMEOUT
        );

        if ($cliResult->success) {
            $data = json_decode(trim($cliResult->output), true);
            if (is_array($data)) {
                foreach ($data['platform'] ?? [] as $pkg) {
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

    /**
     * "composer validate" also fails for other problems in composer.json, so
     * only its lock file message counts.
     */
    private function isLockFileFresh(): bool
    {
        $cliResult = $this->runComposer(
            ['validate', '--no-check-publish', '--no-check-all', '--no-interaction', '--no-ansi'],
            self::INFO_TIMEOUT
        );
        if ($cliResult->success) {
            return true;
        }
        return $cliResult->exitCode === 2
            && !str_contains($cliResult->output . $cliResult->errorOutput, 'lock file is not up to date');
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
     * Get list of installed packages
     *
     * Reads from vendor/composer/installed.json which includes package types.
     * The `composer show --format=json` command doesn't include the type field.
     *
     * @return array<string, array<string, mixed>> Package name => package info
     */
    public function getInstalledPackages(): array
    {
        $data = $this->readProjectFile('vendor/composer/installed.json');

        // installed.json can have packages at root level or under 'packages' key
        $packageList = $data['packages'] ?? $data;
        if (!is_array($packageList)) {
            return [];
        }

        $packages = [];
        foreach ($packageList as $package) {
            if (!isset($package['name'])) {
                continue;
            }
            $packages[$package['name']] = [
                'name' => $package['name'],
                'version' => $package['version'] ?? '',
                'description' => $package['description'] ?? '',
                'type' => $package['type'] ?? '',
                'isFromPackagist' => str_starts_with((string)($package['notification-url'] ?? ''), 'https://packagist.org/'),
            ];
        }

        return $packages;
    }

    /**
     * Get all installed TYPO3 packages (extensions + framework modules).
     *
     * @return array<string, array<string, mixed>>
     */
    public function getInstalledTypo3Packages(): array
    {
        $allPackages = $this->getInstalledPackages();
        return array_filter(
            $allPackages,
            static fn(array $pkg): bool => in_array($pkg['type'] ?? '', self::TYPO3_PACKAGE_TYPES, true)
        );
    }

    /**
     * Get detailed info about an installed package
     *
     * @return array<string, mixed>
     * @throws ComposerCommandFailedException
     */
    public function getPackageInfo(string $packageName): array
    {
        $info = $this->runComposerJson(['show', $packageName]);
        $info['homepage'] = WebLink::sanitize($info['homepage'] ?? null);
        $info['support'] = array_map(WebLink::sanitize(...), (array)($info['support'] ?? []));

        return $info;
    }

    /**
     * Details and all versions of a package, also if it is not installed.
     * Composer asks the repositories in their order and stops at the first with the package.
     *
     * @return array<mixed>
     * @throws ComposerCommandFailedException
     */
    public function getAvailablePackage(string $packageName): array
    {
        return $this->getCached(
            'available_' . md5($packageName),
            false,
            fn(): array => $this->runComposerJson(['show', '--all', $packageName])
        );
    }

    /**
     * Get the `composer outdated` result, served from the cache frontend
     * when possible.
     *
     * Keyed on a fingerprint of composer.lock so any install/update/remove
     * naturally invalidates — and tagged so the orchestrator can flush
     * after an explicit mutation.
     *
     * @throws ComposerCommandFailedException
     * @return array<string, array{current: string, latest: string, latestStatus: string}>
     */
    public function getOutdatedPackagesCached(bool $force = false): array
    {
        /** @var array<string, array{current: string, latest: string, latestStatus: string}> $outdated */
        $outdated = $this->getCached('outdated', $force, $this->getOutdatedPackages(...));
        return $outdated;
    }

    /**
     * Known security problems and abandoned packages, cached like the updates.
     *
     * @throws ComposerCommandFailedException
     * @return array{advisories: list<array<string, string>>, abandoned: array<string, string>}
     */
    public function getAuditCached(bool $force = false): array
    {
        /** @var array{advisories: list<array<string, string>>, abandoned: array<string, string>} $audit */
        $audit = $this->getCached('audit', $force, $this->getAudit(...));
        return $audit;
    }

    /**
     * @throws ComposerCommandFailedException
     * @return array{advisories: list<array<string, string>>, abandoned: array<string, string>}
     */
    public function getAudit(): array
    {
        $cliResult = $this->runComposer(['audit', '--format=json', '--no-interaction', '--no-ansi'], self::INFO_TIMEOUT);
        // The exit code is not 0 if there are findings, so only the JSON tells whether it worked.
        $data = json_decode($cliResult->output, true);
        if (!is_array($data) || !is_array($data['advisories'] ?? null)) {
            throw new ComposerCommandFailedException(
                sprintf('"composer audit" failed: %s', trim($cliResult->errorOutput)),
                1798318008
            );
        }

        $advisories = [];
        foreach ($data['advisories'] as $package => $packageAdvisories) {
            foreach ($packageAdvisories as $advisory) {
                $advisories[] = [
                    'package' => (string)$package,
                    'title' => (string)($advisory['title'] ?? ''),
                    'cve' => (string)($advisory['cve'] ?? ''),
                    'severity' => (string)($advisory['severity'] ?? ''),
                    'affectedVersions' => (string)($advisory['affectedVersions'] ?? ''),
                    'link' => WebLink::sanitize($advisory['link'] ?? null),
                ];
            }
        }

        return [
            'advisories' => $advisories,
            // Package => suggested replacement, if any
            'abandoned' => array_map(static fn(mixed $replacement): string => (string)$replacement, $data['abandoned'] ?? []),
        ];
    }

    /**
     * @param callable(): array<mixed> $load
     * @return array<mixed>
     */
    private function getCached(string $prefix, bool $force, callable $load): array
    {
        $identifier = $this->buildLockCacheIdentifier($prefix);
        if (!$force) {
            $cached = $this->cache->get($identifier);
            if (is_array($cached)) {
                return $cached;
            }
        }
        $fresh = $load();
        $this->cache->set($identifier, $fresh, [self::CACHE_TAG_OUTDATED], self::COMPOSER_OUTDATED_TTL);
        return $fresh;
    }

    private function buildLockCacheIdentifier(string $prefix): string
    {
        $lockPath = Environment::getProjectPath() . '/composer.lock';
        if (file_exists($lockPath)) {
            $mtime = filemtime($lockPath);
            $size = filesize($lockPath);
            $fingerprint = sprintf('%d-%d', $mtime === false ? 0 : $mtime, $size === false ? 0 : $size);
        } else {
            $fingerprint = 'no-lock';
        }
        return $prefix . '_' . hash('sha256', $fingerprint);
    }

    /**
     * Get all outdated packages (uncached — use `getOutdatedPackagesCached()`
     * from request handlers unless you specifically want to bypass the
     * cache frontend).
     *
     * @throws ComposerCommandFailedException
     * @return array<string, array{current: string, latest: string, latestStatus: string}>
     */
    public function getOutdatedPackages(): array
    {
        $data = $this->runComposerJson(['outdated']);

        $outdated = [];
        foreach ($data['installed'] ?? [] as $package) {
            $name = $package['name'] ?? '';
            if ($name === '') {
                continue;
            }
            // "[none matched]": there is no other version, e.g. for a path repository.
            if (($package['latest'] ?? '') === '[none matched]') {
                continue;
            }
            $outdated[$name] = [
                'current' => $package['version'] ?? '',
                'latest' => $package['latest'] ?? '',
                'latestStatus' => $package['latest-status'] ?? '',
            ];
        }

        return $outdated;
    }

    /**
     * Get dependency tree for all installed packages
     *
     * Uses `composer show -t --format=json` to get hierarchical dependency data.
     *
     * @param bool $directOnly When true, show only direct dependencies
     * @return array<string, mixed> Dependency tree structure
     * @throws ComposerCommandFailedException
     */
    public function getDependencyTree(bool $directOnly = false): array
    {
        return $this->runComposerJson($directOnly ? ['show', '-t', '--direct'] : ['show', '-t']);
    }

    /**
     * Run TYPO3 extension:setup command after package changes
     *
     * This activates newly installed extensions and updates the database schema.
     */
    public function runExtensionSetup(): ComposerResult
    {
        $cliResult = $this->cliRunner->run($this->getTypo3Binary(), ['extension:setup'], self::OPERATION_TIMEOUT, $this->getEnvironment());

        return new ComposerResult(
            success: $cliResult->success,
            output: $cliResult->output,
            errorOutput: $cliResult->errorOutput,
            exitCode: $cliResult->exitCode,
            isDryRun: false,
        );
    }

    /**
     * Flush TYPO3 caches after extension changes
     */
    public function flushCache(): ComposerResult
    {
        $cliResult = $this->cliRunner->run($this->getTypo3Binary(), ['cache:flush'], self::INFO_TIMEOUT, $this->getEnvironment());

        return new ComposerResult(
            success: $cliResult->success,
            output: $cliResult->output,
            errorOutput: $cliResult->errorOutput,
            exitCode: $cliResult->exitCode,
            isDryRun: false,
        );
    }

    /**
     * Start a TYPO3 command that keeps running after the current request
     *
     * @param list<string> $arguments
     * @return string|null The reason why it could not be started
     */
    public function startTypo3Command(array $arguments, string $logFile): ?string
    {
        // The context may be set in the web server only.
        $environment = ['TYPO3_CONTEXT' => (string)Environment::getContext()] + $this->getEnvironment();

        return $this->cliRunner->start($this->getTypo3Binary(), $arguments, $logFile, $environment);
    }

    /**
     * Get the path to the TYPO3 CLI binary
     */
    private function getTypo3Binary(): string
    {
        return $this->binaryProvider->getBinDir() . '/typo3';
    }

    /**
     * Require (install) one or more packages.
     *
     * @param list<string> $packages Package names, optionally with a version: "vendor/name:^1.0"
     * @param bool $dryRun When true, only simulates the operation
     */
    public function requirePackages(array $packages, bool $dryRun = true, OperationOptions $options = new OperationOptions()): ComposerResult
    {
        $arguments = ['require', ...$packages];
        // Without the option Composer moves a package from "require-dev" to "require".
        if ($options->dev || $this->areDevelopmentPackages($packages)) {
            $arguments[] = '--dev';
        }
        if (str_contains(implode(' ', $packages), ':')) {
            // Another version of an installed package mostly needs other versions of its dependencies.
            $arguments[] = '--with-all-dependencies';
        }
        return $this->executeComposerCommand($arguments, $dryRun);
    }

    /**
     * Update the given packages, or all if there are none.
     *
     * Passes `--with-all-dependencies` so dependencies of dependencies are
     * bumped within their version constraints — matches what users expect
     * when they click "Update" on a single package.
     *
     * @param list<string> $packageNames
     */
    public function updatePackages(array $packageNames, bool $dryRun = true, OperationOptions $options = new OperationOptions()): ComposerResult
    {
        $arguments = ['update', ...$packageNames];
        if ($packageNames !== []) {
            $arguments[] = '--with-all-dependencies';
            // Without packages this option would prevent every update.
            if ($options->minimalChanges) {
                $arguments[] = '--minimal-changes';
            }
        }
        if ($options->patchOnly) {
            $arguments[] = '--patch-only';
        }
        return $this->executeComposerCommand($arguments, $dryRun);
    }

    /**
     * @param list<string> $packageNames
     */
    public function removePackages(array $packageNames, bool $dryRun = true): ComposerResult
    {
        $arguments = ['remove', ...$packageNames];
        // Without the option Composer keeps the package and still reports success.
        if ($this->areDevelopmentPackages($packageNames)) {
            $arguments[] = '--dev';
        }
        return $this->executeComposerCommand($arguments, $dryRun);
    }

    /**
     * Restore the packages in the versions of composer.lock
     */
    public function installFromLock(bool $dryRun = true): ComposerResult
    {
        return $this->executeComposerCommand(['install'], $dryRun);
    }

    /**
     * Download packages again. Composer has no dry run for it.
     *
     * @param list<string> $packageNames
     */
    public function reinstallPackages(array $packageNames): ComposerResult
    {
        return $this->executeComposerCommand(['reinstall', ...$packageNames], false);
    }

    public function dumpAutoload(): ComposerResult
    {
        return $this->executeComposerCommand(['dump-autoload'], false);
    }

    /**
     * Clear the downloads of Composer, not the cache of this module
     */
    public function clearComposerCache(): ComposerResult
    {
        return $this->executeComposerCommand(['clear-cache'], false);
    }

    /**
     * Update a composer.phar that this module downloaded. Composer verifies the signature.
     */
    public function updateComposer(): ComposerResult
    {
        return $this->executeComposerCommand(['self-update', '--2'], false);
    }

    /**
     * Raise the required versions in composer.json to the installed ones
     */
    public function bumpRequirements(bool $dryRun = true): ComposerResult
    {
        $result = $this->executeComposerCommand(['bump'], $dryRun);
        // Its dry run fails if there is something to change.
        if ($dryRun && $result->exitCode === 1 && str_contains($result->output . $result->errorOutput, 'would be updated with')) {
            return new ComposerResult(true, $result->output, $result->errorOutput, 0, true, $result->command);
        }
        return $result;
    }

    /**
     * Files that were changed in the installed packages, which an update overwrites
     *
     * @return array<string, list<string>>|null Package name => changes, null if the check failed
     */
    public function getLocalChanges(): ?array
    {
        $result = $this->runComposer(['status', '-v', '--no-interaction', '--no-ansi'], self::INFO_TIMEOUT);
        // Bit mask: 1 = changed files, 2 = unpushed commits, 4 = other version checked out
        if ($result->exitCode < 0 || $result->exitCode > 7 || ($result->exitCode !== 0 && trim($result->output) === '')) {
            return null;
        }

        $changes = [];
        $package = null;
        foreach (explode("\n", $result->output) as $line) {
            if (preg_match('#([^/\\\\]+)[/\\\\]([^/\\\\]+):\s*$#', $line, $match) === 1 && !str_starts_with($line, ' ')) {
                // Composer only replaces the link of a local package, not its files.
                $package = is_link(rtrim($line, ": \r")) ? null : $match[1] . '/' . $match[2];
            } elseif ($package !== null && trim($line) !== '' && preg_match('/^\s+From \S+ .*to \S+/', $line) !== 1) {
                $changes[$package][] = trim($line);
            }
        }
        return $changes;
    }

    /**
     * @param list<string> $packages Package names, optionally with a version
     */
    private function areDevelopmentPackages(array $packages): bool
    {
        $development = array_map(strtolower(...), array_keys((array)($this->readProjectFile('composer.json')['require-dev'] ?? [])));
        $names = array_map(static fn(string $package): string => strtolower(explode(':', $package, 2)[0]), $packages);

        return $names !== [] && array_diff($names, $development) === [];
    }

    /**
     * Composer installs development packages by default, even if the project
     * was installed without them, as usual on production servers.
     *
     * @return list<string>
     */
    private function getNoDevOption(string $command): array
    {
        $option = match ($command) {
            'install', 'update' => '--no-dev',
            'require', 'remove' => '--update-no-dev',
            default => null,
        };
        $isInstalledWithoutDev = ($this->readProjectFile('vendor/composer/installed.json')['dev'] ?? true) === false;

        return $option !== null && $isInstalledWithoutDev ? [$option] : [];
    }

    /**
     * @return array<mixed> Empty if the file is missing or invalid
     */
    private function readProjectFile(string $path): array
    {
        $path = Environment::getProjectPath() . '/' . $path;
        $content = is_file($path) ? file_get_contents($path) : false;
        $data = $content === false ? null : json_decode($content, true);

        return is_array($data) ? $data : [];
    }

    /**
     * Execute a composer command that changes something with the
     * standard non-interactive flags. Centralizes the symfony/process boilerplate
     * and the display-command formatting so the public API methods stay tiny.
     *
     * @param list<string> $args Composer subcommand + positional arguments
     */
    private function executeComposerCommand(array $args, bool $dryRun): ComposerResult
    {
        $args = [...$args, ...$this->getNoDevOption($args[0])];
        $args[] = '--no-interaction';
        $args[] = '--no-ansi';
        if ($dryRun) {
            $args[] = '--dry-run';
        }

        $cliResult = $this->runComposer($args, self::OPERATION_TIMEOUT);

        return new ComposerResult(
            success: $cliResult->success,
            output: $cliResult->output,
            errorOutput: $cliResult->errorOutput,
            exitCode: $cliResult->exitCode,
            isDryRun: $dryRun,
            command: $this->buildDisplayCommand($args),
        );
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

    /**
     * Run a Composer command that returns JSON
     *
     * @param list<string> $arguments
     * @return array<string, mixed>
     * @throws ComposerCommandFailedException
     */
    private function runComposerJson(array $arguments): array
    {
        $cliResult = $this->runComposer(
            [...$arguments, '--format=json', '--no-interaction', '--no-ansi'],
            self::INFO_TIMEOUT
        );
        $data = $cliResult->success ? json_decode($cliResult->output, true) : null;
        if (!is_array($data)) {
            throw new ComposerCommandFailedException(
                sprintf('"composer %s" failed: %s', $arguments[0], trim($cliResult->errorOutput)),
                1798318002
            );
        }
        return $data;
    }

    /**
     * Run Composer with the matching PHP binary
     *
     * @param list<string> $arguments Composer arguments (without the binary)
     */
    public function runComposer(array $arguments, int $timeout): CliResult
    {
        return $this->cliRunner->run($this->binaryProvider->getPath(), $arguments, $timeout, $this->getEnvironment());
    }

    /**
     * Get environment variables for composer process
     *
     * @return array<string, string>
     */
    private function getEnvironment(): array
    {
        $env = [];

        // Set COMPOSER_HOME if not already set
        $composerHome = getenv('COMPOSER_HOME');
        if ($composerHome === false) {
            $env['COMPOSER_HOME'] = Environment::getVarPath() . '/composer';
        }

        // Disable ANSI colors
        $env['NO_COLOR'] = '1';
        // Keep error messages on one line, so they can be parsed
        $env['COLUMNS'] = '1000';

        return $env;
    }
}

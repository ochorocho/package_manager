<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\ProcessResult;
use Ochorocho\PackageManager\Exception\ComposerCommandException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Reads information about the installed packages
 */
class PackageQueryService
{
    private const TYPO3_PACKAGE_TYPES = ['typo3-cms-extension', 'typo3-cms-framework'];
    // `composer outdated` asks the registry of every package and is slow
    private const TIMEOUT = 120;
    /**
     * How long to keep the `composer outdated` result in the cache frontend
     * (seconds). Orchestrator flushes the tag on every successful
     * require/update/remove, so this is only a safety net against slow
     * revalidation when no writes happen.
     */
    private const COMPOSER_OUTDATED_TTL = 900;
    public const CACHE_TAG_OUTDATED = 'composer_outdated';

    public function __construct(
        private readonly ProcessRunner $processRunner,
        #[Autowire(service: 'cache.package_manager')]
        private readonly FrontendInterface $cache,
    ) {}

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
        $installedJsonPath = Environment::getProjectPath() . '/vendor/composer/installed.json';

        if (!file_exists($installedJsonPath)) {
            return [];
        }

        $content = file_get_contents($installedJsonPath);
        if ($content === false) {
            return [];
        }

        $data = json_decode($content, true);
        if (!is_array($data)) {
            return [];
        }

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
     * @throws ComposerCommandException
     */
    public function getPackageInfo(string $packageName): array
    {
        $process = $this->processRunner->runComposer(['show', $packageName, '--format=json', '--no-interaction', '--no-ansi'], self::TIMEOUT);

        return $this->decode($process);
    }

    /**
     * Get the `composer outdated` result, served from the cache frontend
     * when possible.
     *
     * Keyed on a fingerprint of composer.lock so any install/update/remove
     * naturally invalidates — and tagged so the orchestrator can flush
     * after an explicit mutation.
     *
     * @return array<string, array{current: string, latest: string, latestStatus: string}>
     * @throws ComposerCommandException A failure is not cached
     */
    public function getOutdatedPackagesCached(bool $force = false): array
    {
        $identifier = $this->buildOutdatedCacheIdentifier();
        if (!$force) {
            $cached = $this->cache->get($identifier);
            if (is_array($cached)) {
                /** @var array<string, array{current: string, latest: string, latestStatus: string}> $cached */
                return $cached;
            }
        }
        $fresh = $this->getOutdatedPackages();
        $this->cache->set($identifier, $fresh, [self::CACHE_TAG_OUTDATED], self::COMPOSER_OUTDATED_TTL);
        return $fresh;
    }

    private function buildOutdatedCacheIdentifier(): string
    {
        $lockPath = Environment::getProjectPath() . '/composer.lock';
        if (file_exists($lockPath)) {
            $mtime = filemtime($lockPath);
            $size = filesize($lockPath);
            $fingerprint = sprintf('%d-%d', $mtime === false ? 0 : $mtime, $size === false ? 0 : $size);
        } else {
            $fingerprint = 'no-lock';
        }
        return 'outdated_' . hash('sha256', $fingerprint);
    }

    /**
     * Get all outdated packages (uncached — use `getOutdatedPackagesCached()`
     * from request handlers unless you specifically want to bypass the
     * cache frontend).
     *
     * @return array<string, array{current: string, latest: string, latestStatus: string}>
     * @throws ComposerCommandException
     */
    public function getOutdatedPackages(): array
    {
        $process = $this->processRunner->runComposer(['outdated', '--format=json', '--no-interaction', '--no-ansi'], self::TIMEOUT);

        $outdated = [];
        foreach ($this->decode($process)['installed'] ?? [] as $package) {
            $name = $package['name'] ?? '';
            if ($name === '') {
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
     * @throws ComposerCommandException
     */
    public function getDependencyTree(bool $directOnly = false): array
    {
        $args = ['show', '-t', '--format=json', '--no-interaction', '--no-ansi'];
        if ($directOnly) {
            $args[] = '--direct';
        }

        $process = $this->processRunner->runComposer($args, self::TIMEOUT);

        return $this->decode($process);
    }

    /**
     * @return array<mixed>
     * @throws ComposerCommandException
     */
    private function decode(ProcessResult $process): array
    {
        if (!$process->success) {
            throw ComposerCommandException::fromProcess($process);
        }
        $data = json_decode(trim($process->output), true);
        if (!is_array($data)) {
            throw new ComposerCommandException('Composer returned no valid JSON', 1798300803);
        }

        return $data;
    }
}

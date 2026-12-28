<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Cli\AnsiText;
use Ochorocho\PackageManager\Dto\WebLink;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\File\JsonFile;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Reads the installed packages, their updates and problems
 *
 * "latest" can be outside of the version constraints of the project, "installable"
 * is the version that an update installs, null if there is none.
 *
 * @phpstan-type OutdatedPackage array{current: string, latest: string, latestStatus: string, installable: string|null}
 */
class PackageInformationService
{
    /**
     * "composer outdated" asks all repositories, so its result is cached. Every
     * operation flushes the tag, the lifetime covers changes outside of TYPO3.
     */
    public const CACHE_TAG_OUTDATED = 'composer_outdated';
    private const LIFETIME = 900; // 15 minutes
    private const TYPO3_PACKAGE_TYPES = ['typo3-cms-extension', 'typo3-cms-framework'];

    public function __construct(
        #[Autowire(service: 'cache.package_manager')]
        private readonly FrontendInterface $cache,
        private readonly ComposerRunner $composer,
        private readonly ComposerService $composerService,
        private readonly ComposerOutputParser $outputParser,
        private readonly LoggerInterface $logger,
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
        $data = JsonFile::inProject('vendor/composer/installed.json')->read();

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
                'requires' => $package['require'] ?? [],
                'replaces' => array_keys($package['replace'] ?? []),
                'isLocal' => ($package['dist']['type'] ?? '') === 'path',
                'isFromPackagist' => str_starts_with((string)($package['notification-url'] ?? ''), 'https://packagist.org/'),
            ];
        }

        return $packages;
    }

    /**
     * Names of the packages in composer.json
     *
     * @return array{require: list<string>, require-dev: list<string>}
     */
    public function getRequirements(): array
    {
        $composerJson = JsonFile::inProject('composer.json')->read();

        return [
            'require' => array_map(strval(...), array_keys((array)($composerJson['require'] ?? []))),
            'require-dev' => array_map(strval(...), array_keys((array)($composerJson['require-dev'] ?? []))),
        ];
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
        $info = $this->composer->runJson(['show', $packageName]);
        $info['homepage'] = WebLink::sanitize($info['homepage'] ?? null);
        $info['support'] = array_map(WebLink::sanitize(...), (array)($info['support'] ?? []));

        return $info;
    }

    /**
     * Details and all versions of a package, also if it is not installed. The
     * details are those of the latest version, unless another one is given.
     * Composer asks the repositories in their order and stops at the first with the package.
     *
     * @return array<mixed>
     * @throws ComposerCommandFailedException
     */
    public function getAvailablePackage(string $packageName, ?string $version = null): array
    {
        $arguments = $version === null ? [$packageName] : [$packageName, $version];

        return $this->getCached(
            'available_' . md5(implode(' ', $arguments)),
            false,
            fn(): array => $this->composer->runJson(['show', '--all', ...$arguments])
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
     * @return array<string, OutdatedPackage>
     */
    public function getOutdatedPackagesCached(bool $force = false): array
    {
        /** @var array<string, OutdatedPackage> $outdated */
        $outdated = $this->getCached('outdated_packages', $force, $this->getOutdatedPackages(...));
        return $outdated;
    }

    /**
     * Get all outdated packages (uncached — use `getOutdatedPackagesCached()`
     * from request handlers unless you specifically want to bypass the
     * cache frontend).
     *
     * @throws ComposerCommandFailedException
     * @return array<string, OutdatedPackage>
     */
    public function getOutdatedPackages(): array
    {
        $data = $this->composer->runJson(['outdated']);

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
                'installable' => null,
            ];
        }

        if ($outdated !== []) {
            foreach ($this->getInstallableUpdates() as $name => $version) {
                if (isset($outdated[$name])) {
                    $outdated[$name]['installable'] = $version;
                }
            }
        }

        return $outdated;
    }

    /**
     * Only Composer knows which updates fit all constraints, so ask for a preview.
     *
     * @return array<string, string> Package name => version
     */
    private function getInstallableUpdates(): array
    {
        $result = $this->composerService->updatePackages([]);
        if (!$result->success) {
            $this->logger->warning('The installable updates are unknown: {output}', ['output' => AnsiText::removeColors($result->errorOutput)]);
            return [];
        }

        $versions = [];
        foreach ($this->outputParser->parse($result->output, $result->errorOutput)['operations'] as $operation) {
            if ($operation['action'] === 'updating' && isset($operation['newVersion'])) {
                $versions[$operation['package']] = $operation['newVersion'];
            }
        }
        return $versions;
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
        $cliResult = $this->composer->run(['audit', '--format=json', '--no-interaction', '--no-ansi']);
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
        return $this->composer->runJson($directOnly ? ['show', '-t', '--direct'] : ['show', '-t']);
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
        $this->cache->set($identifier, $fresh, [self::CACHE_TAG_OUTDATED], self::LIFETIME);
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
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\VersionConstraint;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Exception\SearchFailedException;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Information\Typo3Version;

/**
 * Versions and suggestions of a package from the repository it belongs to
 *
 * Only public packages are looked up on packagist.org, which is faster.
 * Composer reads all others, so their names stay with their repository.
 *
 * @phpstan-type Version array{version: string, time: string, php: string, typo3: string, extensions?: array<string, string>}
 */
class PackageDetailsService
{
    private const MAX_VERSIONS = 20;
    private const CORE_TYPE = 'typo3-cms-framework';

    public function __construct(
        private readonly PackageInformationService $packageInformation,
        private readonly PackagistService $packagistService,
        private readonly RepositoryService $repositoryService,
        private readonly Typo3Version $typo3Version,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The most recent versions
     *
     * @return array<string, Version>
     */
    public function getVersions(string $packageName): array
    {
        return array_slice($this->getAllVersions($packageName), 0, self::MAX_VERSIONS, true);
    }

    /**
     * The most recent versions that allow the installed TYPO3 and PHP, and the
     * installed version. Other packages can still prevent them.
     *
     * @return list<array{version: string, time: string, isCompatible: bool|null}> isCompatible is null if the requirements are not known
     */
    public function getCompatibleVersions(string $packageName): array
    {
        $installed = $this->packageInformation->getInstalledPackages();
        $package = $installed[$packageName] ?? [];
        $corePackages = array_filter($installed, static fn(array $package): bool => ($package['type'] ?? '') === self::CORE_TYPE);

        $versions = [];
        $count = 0;
        foreach ($this->getAllVersions($packageName) as $version) {
            $isInstalled = $version['version'] === ($package['version'] ?? '');
            $isCompatible = isset($corePackages[$packageName])
                // TYPO3 is updated as a whole, its packages require each other in the same version.
                ? VersionConstraint::allows('^' . $this->typo3Version->getMajorVersion(), $version['version'])
                : $this->isCompatible($version, $corePackages);
            if (!$isInstalled && ($isCompatible === false || $count >= self::MAX_VERSIONS)) {
                continue;
            }
            $count++;
            $versions[] = ['version' => $version['version'], 'time' => $version['time'], 'isCompatible' => $isCompatible];
        }

        return $versions;
    }

    /**
     * @param Version $version
     * @param array<string, array<string, mixed>> $corePackages
     */
    private function isCompatible(array $version, array $corePackages): ?bool
    {
        if (!isset($version['extensions'])) {
            return null;
        }
        if ($version['php'] !== '' && !VersionConstraint::allows($version['php'], PHP_VERSION)) {
            return false;
        }
        foreach (array_intersect_key($version['extensions'], $corePackages) as $constraint) {
            if (!VersionConstraint::allows($constraint, $this->typo3Version->getVersion())) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, Version>
     */
    private function getAllVersions(string $packageName): array
    {
        $isPublic = ($this->packageInformation->getInstalledPackages()[$packageName]['isFromPackagist'] ?? false) === true;
        if ($isPublic && $this->repositoryService->isPackagistEnabled()) {
            return $this->readFromPackagist($packageName, $this->packagistService->getPackageVersions(...));
        }

        $versions = [];
        foreach ((array)($this->readWithComposer($packageName)['versions'] ?? []) as $version) {
            $versions[(string)$version] = ['version' => (string)$version, 'time' => '', 'php' => '', 'typo3' => ''];
        }

        return $versions;
    }

    /**
     * @param bool $isPublic Whether the package was found on packagist.org
     * @return array<string, string> Package name => reason
     */
    public function getSuggestions(string $packageName, bool $isPublic): array
    {
        if ($isPublic && $this->repositoryService->isPackagistEnabled()) {
            return $this->readFromPackagist($packageName, $this->packagistService->getPackageSuggestions(...));
        }

        return (array)($this->readWithComposer($packageName)['suggests'] ?? []);
    }

    /**
     * @template T of array<string, mixed>
     * @param callable(string): T $read
     * @return T|array{} Empty if packagist.org does not answer, the package is usable without
     */
    private function readFromPackagist(string $packageName, callable $read): array
    {
        try {
            return $read($packageName);
        } catch (SearchFailedException $e) {
            $this->logger->warning('{package} could not be read from packagist.org', ['package' => $packageName, 'exception' => $e]);
            return [];
        }
    }

    /**
     * @return array<mixed> Empty if the repository can't be read, the package is usable without
     */
    private function readWithComposer(string $packageName): array
    {
        try {
            return $this->packageInformation->getAvailablePackage($packageName);
        } catch (ComposerCommandFailedException $e) {
            $this->logger->warning('Versions and suggestions of {package} could not be read', ['package' => $packageName, 'exception' => $e]);
            return [];
        }
    }
}

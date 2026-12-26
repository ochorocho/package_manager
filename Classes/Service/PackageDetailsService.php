<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Psr\Log\LoggerInterface;

/**
 * Versions and suggestions of a package from the repository it belongs to
 *
 * Only public packages are looked up on packagist.org, which is faster.
 * Composer reads all others, so their names stay with their repository.
 */
class PackageDetailsService
{
    private const MAX_VERSIONS = 20;

    public function __construct(
        private readonly ComposerService $composerService,
        private readonly PackagistService $packagistService,
        private readonly RepositoryService $repositoryService,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return array<string, array{version: string, time: string, php: string, typo3: string}>
     */
    public function getVersions(string $packageName): array
    {
        $isPublic = ($this->composerService->getInstalledPackages()[$packageName]['isFromPackagist'] ?? false) === true;
        if ($isPublic && $this->repositoryService->isPackagistEnabled()) {
            return $this->packagistService->getPackageVersions($packageName);
        }

        $versions = [];
        foreach (array_slice((array)($this->readWithComposer($packageName)['versions'] ?? []), 0, self::MAX_VERSIONS) as $version) {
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
            return $this->packagistService->getPackageSuggestions($packageName);
        }

        return (array)($this->readWithComposer($packageName)['suggests'] ?? []);
    }

    /**
     * @return array<mixed> Empty if the repository can't be read, the package is usable without
     */
    private function readWithComposer(string $packageName): array
    {
        try {
            return $this->composerService->getAvailablePackage($packageName);
        } catch (ComposerCommandFailedException $e) {
            $this->logger->warning('Versions and suggestions of {package} could not be read', ['package' => $packageName, 'exception' => $e]);
            return [];
        }
    }
}

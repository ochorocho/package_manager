<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use TYPO3\CMS\Core\Information\Typo3Version;

/**
 * Checks what prevents the next major version of TYPO3. Changes nothing.
 *
 * @phpstan-type Package array{name: string, version: string, status: 'ready'|'update'|'local'|'blocked'|'unknown', constraint: string, newVersion: string}
 */
class UpgradeReadinessService
{
    private const CORE = 'typo3/cms-core';

    public function __construct(
        private readonly PackageInformationService $packageInformation,
        private readonly PackageDetailsService $packageDetails,
        private readonly Typo3Version $typo3Version,
    ) {}

    /**
     * @return array{
     *     major: int,
     *     version: string|null,
     *     isReleased: bool,
     *     php: array{version: string, constraint: string, isMet: bool},
     *     missingExtensions: list<string>,
     *     packages: list<Package>
     * } "version" is null if there is no next major version, not even in development
     * @throws ComposerCommandFailedException
     */
    public function check(): array
    {
        $major = $this->typo3Version->getMajorVersion() + 1;
        $versions = array_map(strval(...), (array)($this->packageInformation->getAvailablePackage(self::CORE)['versions'] ?? []));
        $version = $this->findVersion($versions, $major);
        $requirements = $version === null ? [] : (array)($this->packageInformation->getAvailablePackage(self::CORE, $version)['requires'] ?? []);
        $php = (string)($requirements['php'] ?? '*');

        return [
            'major' => $major,
            'version' => $version,
            'isReleased' => $version !== null && VersionParser::parseStability($version) === 'stable',
            'php' => ['version' => PHP_VERSION, 'constraint' => $php, 'isMet' => $this->allows($php, PHP_VERSION)],
            'missingExtensions' => $this->getMissingExtensions($requirements),
            'packages' => $version === null ? [] : $this->checkPackages($version),
        ];
    }

    /**
     * The latest release, or the development version if there is none
     *
     * @param array<string> $versions
     */
    private function findVersion(array $versions, int $major): ?string
    {
        $candidates = array_filter($versions, static fn(string $version): bool => preg_match('/^v?' . $major . '\./', $version) === 1);
        $releases = array_filter($candidates, static fn(string $version): bool => VersionParser::parseStability($version) === 'stable');

        return Semver::rsort($releases !== [] ? $releases : $candidates)[0] ?? null;
    }

    /**
     * @param array<string, string> $requirements
     * @return list<string>
     */
    private function getMissingExtensions(array $requirements): array
    {
        $extensions = array_map(
            static fn(string $name): string => substr($name, 4),
            array_filter(array_keys($requirements), static fn(string $name): bool => str_starts_with($name, 'ext-'))
        );

        return array_values(array_filter($extensions, static fn(string $name): bool => !extension_loaded($name)));
    }

    /**
     * All packages that need TYPO3, without TYPO3 itself
     *
     * @return list<Package>
     */
    private function checkPackages(string $version): array
    {
        $installed = $this->packageInformation->getInstalledPackages();
        $isCore = static fn(array $package): bool => $package['type'] === 'typo3-cms-framework';
        $corePackages = array_filter($installed, $isCore);

        $packages = [];
        foreach (array_diff_key($installed, $corePackages) as $name => $package) {
            $requirements = array_intersect_key($package['requires'], $corePackages);
            if ($requirements === []) {
                continue;
            }
            $blocking = array_filter($requirements, fn(string $constraint): bool => !$this->allows($constraint, $version));
            $isLocal = $package['isLocal'] === true;
            $newVersion = $blocking !== [] && !$isLocal ? $this->findUpdate($name, $version) : null;
            $packages[] = [
                'name' => $name,
                'version' => $package['version'],
                'status' => match (true) {
                    $blocking === [] => 'ready',
                    $isLocal => 'local',
                    $newVersion === null => 'unknown',
                    $newVersion === '' => 'blocked',
                    default => 'update',
                },
                'constraint' => (string)($blocking !== [] ? reset($blocking) : $requirements[self::CORE] ?? reset($requirements)),
                'newVersion' => (string)$newVersion,
            ];
        }

        return $packages;
    }

    /**
     * The latest release that allows the version of TYPO3
     *
     * @return string|null Empty if there is none, null if the requirements of the releases are not known
     */
    private function findUpdate(string $packageName, string $version): ?string
    {
        $isKnown = false;
        foreach ($this->packageDetails->getVersions($packageName) as $release) {
            if ($release['typo3'] === '' || VersionParser::parseStability($release['version']) !== 'stable') {
                continue;
            }
            $isKnown = true;
            if ($this->allows($release['typo3'], $version)) {
                return $release['version'];
            }
        }

        return $isKnown ? '' : null;
    }

    private function allows(string $constraint, string $version): bool
    {
        try {
            return Semver::satisfies($version, $constraint);
        } catch (\UnexpectedValueException) {
            return false;
        }
    }
}

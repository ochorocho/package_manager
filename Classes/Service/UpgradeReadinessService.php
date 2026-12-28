<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Ochorocho\PackageManager\Dto\VersionConstraint;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Information\Typo3Version;

/**
 * Checks what prevents the next major version of TYPO3. Changes nothing.
 *
 * @phpstan-import-type Wizard from UpgradeWizardList
 * @phpstan-type Package array{name: string, version: string, status: 'ready'|'update'|'local'|'blocked'|'unknown', constraint: string, newVersion: string, isFixed: bool}
 */
class UpgradeReadinessService
{
    private const CORE = 'typo3/cms-core';
    // A copy of the packages and the cache of Composer
    private const REQUIRED_SPACE = 500 * 1024 * 1024;

    public function __construct(
        private readonly PackageInformationService $packageInformation,
        private readonly PackageDetailsService $packageDetails,
        private readonly UpgradeWizardList $upgradeWizards,
        private readonly Typo3Version $typo3Version,
        private readonly UpgradePermission $upgradePermission,
        private readonly UpgradeProgress $upgradeProgress,
    ) {}

    /**
     * @return array{
     *     major: int,
     *     version: string|null,
     *     isReleased: bool,
     *     php: array{version: string, constraint: string, isMet: bool},
     *     missingExtensions: list<string>,
     *     freeSpace: array{megabytes: int, isMet: bool}|null,
     *     wizards: list<Wizard>,
     *     packages: list<Package>,
     *     upgrade: array{packages: list<string>, commands: list<string>, isAllowed: bool, continue: list<string>, restore: list<string>}
     * } "version" is null if there is no next major version, not even in development.
     *   "freeSpace" is null if it is not known.
     * @throws ComposerCommandFailedException
     * @throws ComposerNotFoundException
     */
    public function check(): array
    {
        $major = $this->typo3Version->getMajorVersion() + 1;
        $versions = array_map(strval(...), (array)($this->packageInformation->getAvailablePackage(self::CORE)['versions'] ?? []));
        $version = $this->findVersion($versions, $major);
        $requirements = $version === null ? [] : (array)($this->packageInformation->getAvailablePackage(self::CORE, $version)['requires'] ?? []);
        $php = (string)($requirements['php'] ?? '*');
        $installed = $this->packageInformation->getInstalledPackages();
        $corePackages = array_filter($installed, static fn(array $package): bool => $package['type'] === 'typo3-cms-framework');
        $packages = $version === null ? [] : $this->checkPackages($version, $installed, $corePackages);
        $command = $version === null
            ? null
            : UpgradeCommand::create($version, $this->packageInformation->getRequirements(), $this->getCoreNames($corePackages), $packages);

        return [
            'major' => $major,
            'version' => $version,
            'isReleased' => $version !== null && VersionParser::parseStability($version) === 'stable',
            'php' => ['version' => PHP_VERSION, 'constraint' => $php, 'isMet' => VersionConstraint::allows($php, PHP_VERSION)],
            'missingExtensions' => $this->getMissingExtensions($requirements),
            'freeSpace' => $this->getFreeSpace(),
            'wizards' => $version === null ? [] : $this->upgradeWizards->getOpenWizards(),
            'packages' => $packages,
            'upgrade' => [
                'packages' => $command->packages ?? [],
                'commands' => $command->commands ?? [],
                'isAllowed' => $this->upgradePermission->isGranted(),
                ...$this->upgradeProgress->getCommands(),
            ],
        ];
    }

    /**
     * With system extensions that became part of another one. A project can still
     * require them, such as "typo3/cms-setup", although they are not installed.
     *
     * @param array<string, array<string, mixed>> $corePackages
     * @return list<string>
     */
    private function getCoreNames(array $corePackages): array
    {
        return array_values(array_unique([...array_keys($corePackages), ...array_merge(...array_column($corePackages, 'replaces'))]));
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
     * @return array{megabytes: int, isMet: bool}|null
     */
    private function getFreeSpace(): ?array
    {
        // The function can be disabled.
        $bytes = function_exists('disk_free_space') ? @disk_free_space(Environment::getProjectPath()) : false;

        return $bytes === false ? null : ['megabytes' => (int)($bytes / 1024 / 1024), 'isMet' => $bytes >= self::REQUIRED_SPACE];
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
     * @param array<string, array<string, mixed>> $installed
     * @param array<string, array<string, mixed>> $corePackages
     * @return list<Package>
     */
    private function checkPackages(string $version, array $installed, array $corePackages): array
    {
        $packages = [];
        foreach (array_diff_key($installed, $corePackages) as $name => $package) {
            $requirements = array_intersect_key($package['requires'], $corePackages);
            if ($requirements === []) {
                continue;
            }
            $blocking = array_filter($requirements, static fn(string $constraint): bool => !VersionConstraint::allows($constraint, $version));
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
                // Composer only looks for stable releases if it has to choose a version.
                'isFixed' => $isLocal || VersionParser::parseStability((string)$package['version']) !== 'stable',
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
            if (VersionConstraint::allows($release['typo3'], $version)) {
                return $release['version'];
            }
        }

        return $isKnown ? '' : null;
    }
}

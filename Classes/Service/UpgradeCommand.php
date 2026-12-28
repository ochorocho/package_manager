<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Composer\Semver\VersionParser;

/**
 * Builds the commands to upgrade TYPO3 to another major version
 *
 * The system extensions need the same version of each other, so all of them
 * have to be named. Other packages that need TYPO3 are named without a
 * version, otherwise Composer keeps the one of composer.json.
 *
 * @phpstan-import-type Package from UpgradeReadinessService
 */
final readonly class UpgradeCommand
{
    /**
     * @param list<string> $packages With versions, as for "composer require"
     * @param list<string> $commands
     */
    private function __construct(
        public array $packages,
        public array $commands,
    ) {}

    /**
     * @param array{require: list<string>, require-dev: list<string>} $requirements Names of the packages in composer.json
     * @param list<string> $corePackages
     * @param list<Package> $packages The other packages that need TYPO3
     */
    public static function create(string $version, array $requirements, array $corePackages, array $packages): self
    {
        $constraint = self::getConstraint($version);
        $names = array_fill_keys($corePackages, $constraint);
        foreach ($packages as $package) {
            // The version of a local package is the one of its directory. Others that already fit can stay as they are.
            if ($package['status'] !== 'local' && !($package['status'] === 'ready' && $package['isFixed'])) {
                $names[$package['name']] = $package['status'] === 'update' ? '^' . ltrim($package['newVersion'], 'v') : '';
            }
        }
        $production = array_intersect_key($names, array_flip($requirements['require']));
        $development = array_intersect_key($names, array_flip($requirements['require-dev']));
        $all = $production + $development;

        return new self(
            // The upgrade needs the versions as well if there are development packages.
            $development === [] ? self::format($all, $corePackages) : self::format($all, array_keys(array_filter($all, static fn(string $constraint): bool => $constraint !== ''))),
            $development === [] ? [
                'composer require ' . self::quote(self::format($all, $corePackages)) . ' --with-all-dependencies',
            ] : array_values(array_filter([
                // One command can't change both sections. Without an update Composer
                // does not look for suitable versions, so they are named.
                self::createRequire($production, ''),
                self::createRequire($development, ' --dev'),
                'composer update ' . implode(' ', array_keys($all)) . ' --with-all-dependencies',
            ], static fn(?string $command): bool => $command !== null)),
        );
    }

    private static function getConstraint(string $version): string
    {
        return VersionParser::parseStability($version) === 'stable' && preg_match('/^v?(\d+\.\d+)/', $version, $matches) === 1
            ? '^' . $matches[1]
            : $version;
    }

    /**
     * @param array<string, string> $names
     * @param list<string> $corePackages
     * @return list<string>
     */
    private static function format(array $names, array $corePackages): array
    {
        return array_map(
            static fn(string $name, string $constraint): string => in_array($name, $corePackages, true) ? $name . ':' . $constraint : $name,
            array_keys($names),
            $names
        );
    }

    /**
     * @param array<string, string> $names
     */
    private static function createRequire(array $names, string $option): ?string
    {
        $changed = array_filter($names, static fn(string $constraint): bool => $constraint !== '');
        $arguments = array_map(static fn(string $name, string $constraint): string => $name . ':' . $constraint, array_keys($changed), $changed);

        return $arguments === [] ? null : 'composer require' . $option . ' --no-update ' . self::quote($arguments);
    }

    /**
     * "^" has a meaning in some shells.
     *
     * @param list<string> $arguments
     */
    private static function quote(array $arguments): string
    {
        return implode(' ', array_map(static fn(string $argument): string => str_contains($argument, ':') ? '"' . $argument . '"' : $argument, $arguments));
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Controller;

use Ochorocho\PackageManager\Dto\PackageInfo;
use Ochorocho\PackageManager\Dto\PackageName;
use Ochorocho\PackageManager\Dto\VersionConstraint;
use Ochorocho\PackageManager\Http\JsonResponder;
use Ochorocho\PackageManager\Http\RequestInput;
use Ochorocho\PackageManager\Search\PackageSearchService;
use Ochorocho\PackageManager\Service\DependencyService;
use Ochorocho\PackageManager\Service\Labels;
use Ochorocho\PackageManager\Service\LicenseService;
use Ochorocho\PackageManager\Service\PackageDetailsService;
use Ochorocho\PackageManager\Service\PackageInformationService;
use Ochorocho\PackageManager\Service\PackageProtectionService;
use Ochorocho\PackageManager\Service\PackagistService;
use Ochorocho\PackageManager\Service\UpgradeReadinessService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;

/**
 * Reads installed and available packages
 */
#[AsController]
class PackageController
{
    public function __construct(
        private readonly PackageInformationService $packageInformation,
        private readonly PackageDetailsService $packageDetailsService,
        private readonly PackageSearchService $packageSearchService,
        private readonly PackageProtectionService $protectionService,
        private readonly DependencyService $dependencyService,
        private readonly LicenseService $licenseService,
        private readonly UpgradeReadinessService $upgradeReadinessService,
        private readonly JsonResponder $json,
        private readonly Labels $labels,
    ) {}

    /**
     * Return the list of installed TYPO3 extension packages.
     *
     * Fast by design — reads `vendor/composer/installed.json` only, no
     * network. "Update available" information comes from a separate
     * `/package-manager/outdated` request so the tab can paint
     * immediately.
     */
    public function getInstalledPackages(ServerRequestInterface $request): ResponseInterface
    {
        $packages = $this->packageInformation->getInstalledTypo3Packages();

        $result = [];
        foreach ($packages as $name => $package) {
            $result[] = [
                'name' => $package['name'],
                'version' => $package['version'],
                'description' => $package['description'],
                'type' => $package['type'],
                'isProtected' => $this->protectionService->isProtected($name),
            ];
        }
        usort($result, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $this->json->success([
            'packages' => $result,
        ]);
    }

    /**
     * Return the `composer outdated` map for all installed packages.
     *
     * Served from the `cache.package_manager` frontend with a 15-minute
     * TTL; invalidated on any successful require/update/remove via the
     * `composer_outdated` tag. Pass `?force=1` to bypass the cache.
     */
    public function getOutdatedPackages(ServerRequestInterface $request): ResponseInterface
    {
        $force = RequestInput::fromQuery($request)->getBool('force');

        return $this->json->run(fn(): array => [
            'outdated' => $this->packageInformation->getOutdatedPackagesCached($force),
        ]);
    }

    /**
     * Return known security problems and abandoned packages. Pass `?force=1` to bypass the cache.
     */
    public function getAudit(ServerRequestInterface $request): ResponseInterface
    {
        $force = RequestInput::fromQuery($request)->getBool('force');

        return $this->json->run(fn(): array => $this->packageInformation->getAuditCached($force));
    }

    /**
     * Return the packages that need the given one
     */
    public function getDependents(ServerRequestInterface $request): ResponseInterface
    {
        $package = RequestInput::fromQuery($request)->getString('package');
        if (!PackageName::isValid($package)) {
            return $this->json->invalidPackageName();
        }

        return $this->json->run(fn(): array => [
            'dependents' => $this->dependencyService->getDependents($package),
        ]);
    }

    /**
     * Return the packages that prevent a version of the given one
     */
    public function getBlockers(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::fromQuery($request);
        $package = $input->getString('package');
        $version = $input->getString('version');
        if (!PackageName::isValid($package)) {
            return $this->json->invalidPackageName();
        }
        if (!VersionConstraint::isValid($version)) {
            return $this->json->error($this->labels->get('error.version'));
        }

        return $this->json->run(fn(): array => $this->dependencyService->getBlockers($package, $version));
    }

    /**
     * Get detailed information about a specific package
     *
     * Combines local composer info with Packagist version data for a complete view.
     */
    public function getPackageInfo(ServerRequestInterface $request): ResponseInterface
    {
        $packageName = RequestInput::fromQuery($request)->getString('package');
        if (!PackageName::isValid($packageName)) {
            return $this->json->invalidPackageName();
        }
        if (!isset($this->packageInformation->getInstalledPackages()[$packageName])) {
            return $this->json->error($this->labels->get('error.notInstalled', $packageName), 404);
        }

        return $this->json->run(function () use ($packageName): array {
            $info = $this->packageInformation->getPackageInfo($packageName);
            $info['availableVersions'] = $this->packageDetailsService->getCompatibleVersions($packageName);

            return ['info' => $info];
        });
    }

    /**
     * Search for packages across all configured repositories and Packagist.
     * Pass `?all=1` for the results of all pages, which are needed to sort them.
     */
    public function searchPackages(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::fromQuery($request);
        $query = $input->getString('q');
        $page = max(1, (int)$input->getString('page', '1'));

        if ($query === '') {
            return $this->json->success([
                'packages' => [],
                'localResults' => [],
                'sources' => [],
                'failures' => [],
                'total' => 0,
                'page' => $page,
                'perPage' => PackagistService::PER_PAGE,
                'totalPages' => 0,
                'isLimited' => false,
            ]);
        }

        $searchResult = $this->packageSearchService->search($query, $page, $input->getBool('extensionsOnly'), $input->getBool('all'));
        $installed = $this->packageInformation->getInstalledPackages();
        $packagist = $searchResult['packagistResults'];

        return $this->json->success([
            'packages' => $this->addInstallationStatus($packagist['packages'], $installed),
            'localResults' => $this->addInstallationStatus($searchResult['localResults'], $installed),
            'sources' => $searchResult['sources'],
            'failures' => $searchResult['failures'],
            'total' => $packagist['total'],
            'page' => $packagist['page'],
            'perPage' => $packagist['perPage'],
            'totalPages' => $packagist['totalPages'],
            'isLimited' => $packagist['isLimited'],
        ]);
    }

    /**
     * Get suggested packages for a specific package
     */
    public function getPackageSuggestions(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::fromQuery($request);
        $packageName = $input->getString('package');
        if (!PackageName::isValid($packageName)) {
            return $this->json->invalidPackageName();
        }

        // Leaves out suggested PHP extensions ("ext-gd"), Composer can't install them.
        $suggestions = array_filter(
            $this->packageDetailsService->getSuggestions($packageName, $input->getBool('isPublic')),
            static fn(string $name): bool => PackageName::isValid($name),
            ARRAY_FILTER_USE_KEY
        );

        return $this->json->success([
            'suggestions' => $suggestions,
        ]);
    }

    /**
     * Get dependency tree for all installed packages
     */
    public function getDependencyTree(ServerRequestInterface $request): ResponseInterface
    {
        $directOnly = RequestInput::fromQuery($request)->getBool('directOnly');

        return $this->json->run(fn(): array => [
            'tree' => $this->packageInformation->getDependencyTree($directOnly),
        ]);
    }

    /**
     * Return licenses and funding links of all packages
     */
    public function getLicenses(ServerRequestInterface $request): ResponseInterface
    {
        return $this->json->run(fn(): array => $this->licenseService->getOverview());
    }

    /**
     * @param array<PackageInfo> $packages
     * @param array<string, array<string, mixed>> $installed
     * @return list<array<string, mixed>>
     */
    private function addInstallationStatus(array $packages, array $installed): array
    {
        return array_values(array_map(
            fn(PackageInfo $package): array => $package->withInstallationStatus(
                isset($installed[$package->name]),
                $installed[$package->name]['version'] ?? '',
                false,
                $this->protectionService->isProtected($package->name)
            )->toArray(),
            $packages
        ));
    }

    /**
     * What prevents the next major version of TYPO3
     */
    public function getUpgradeReadiness(ServerRequestInterface $request): ResponseInterface
    {
        return $this->json->run(fn(): array => ['readiness' => $this->upgradeReadinessService->check()]);
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Search;

use Ochorocho\PackageManager\Dto\PackageInfo;
use Ochorocho\PackageManager\Exception\SearchFailedException;
use Ochorocho\PackageManager\Http\RepositoryClient;
use Ochorocho\PackageManager\Service\PackagistService;
use Ochorocho\PackageManager\Service\RepositoryService;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Aggregator service for searching packages across all configured repositories
 *
 * Searches Packagist (paginated) and all non-Packagist repositories (full list)
 * and returns merged results with source attribution.
 */
class PackageSearchService
{
    private const EXTENSION_TYPE = 'typo3-cms-extension';
    private const PACKAGIST_LABEL = 'Packagist.org';
    private const PACKAGIST_SOURCE = 'packagist.org';

    public function __construct(
        private readonly PackagistService $packagistService,
        private readonly RepositoryService $repositoryService,
        private readonly RepositoryClient $repositoryClient,
        #[Autowire(service: 'cache.package_manager')]
        private readonly FrontendInterface $cache,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Search across all configured repositories + Packagist
     *
     * Each package is returned once, with the repository Composer takes it from.
     * With $all, the page is ignored and Packagist returns as much as it can.
     *
     * @return array{
     *   localResults: list<PackageInfo>,
     *   packagistResults: array{packages: list<PackageInfo>, total: int, page: int, perPage: int, totalPages: int, isLimited: bool},
     *   sources: list<array{label: string, count: int}>,
     *   failures: list<array{label: string, httpStatus: int|null}>
     * }
     */
    public function search(string $query, int $page = 1, bool $extensionsOnly = false, bool $all = false): array
    {
        $failures = [];
        $matches = [];
        $candidates = [];
        $isPackagistListed = false;

        foreach ($this->repositoryService->listRepositories() as $repository) {
            if (RepositoryService::isPackagist($repository['url'])) {
                $candidates[] = [...$repository, 'isPackagist' => true, 'packages' => []];
                $isPackagistListed = true;
                continue;
            }
            $provider = $this->createProvider($repository);
            if ($provider === null) {
                continue;
            }
            try {
                // All packages: Packagist finds some by keywords that are not known here.
                $candidates[] = [...$repository, 'isPackagist' => false, 'packages' => $provider->search('')];
                array_push($matches, ...array_column($provider->search($query), 'name'));
            } catch (SearchFailedException $e) {
                $failures[] = $this->reportFailure($provider->getLabel(), $e);
            }
        }
        if (!$isPackagistListed) {
            // Composer adds it as the last repository.
            $candidates[] = ['isPackagist' => true, 'packages' => [], 'canonical' => true, 'only' => [], 'exclude' => []];
        }

        try {
            $type = $extensionsOnly ? self::EXTENSION_TYPE : '';
            $packagistResults = $all
                ? $this->packagistService->searchAll($query, $type)
                : $this->packagistService->search($query, $page, $type);
        } catch (SearchFailedException $e) {
            $failures[] = $this->reportFailure(self::PACKAGIST_LABEL, $e);
            $packagistResults = ['packages' => [], 'total' => 0, 'page' => $page, 'perPage' => PackagistService::PER_PAGE, 'totalPages' => 0, 'isLimited' => false];
        }
        foreach ($candidates as $key => $candidate) {
            if ($candidate['isPackagist']) {
                $candidates[$key]['packages'] = $packagistResults['packages'];
            }
        }
        array_push($matches, ...array_column($packagistResults['packages'], 'name'));

        $localResults = [];
        $packagistPackages = [];
        foreach (array_intersect_key($this->resolveSources($candidates), array_flip(array_map(strtolower(...), $matches))) as $package) {
            if ($package->source === self::PACKAGIST_SOURCE) {
                $packagistPackages[] = $package;
            } elseif (!$extensionsOnly || in_array($package->type, ['', self::EXTENSION_TYPE], true)) {
                // Some repositories don't provide the type, keep those packages.
                $localResults[] = $package;
            }
        }
        // Without $all, only the packages of this page are known, so those of other pages are counted twice.
        $packagistResults['total'] -= count($packagistResults['packages']) - count($packagistPackages);
        $packagistResults['packages'] = $packagistPackages;

        $counts = array_count_values(array_column($localResults, 'source'));
        if ($packagistResults['total'] > 0) {
            $counts[self::PACKAGIST_LABEL] = $packagistResults['total'];
        }

        return [
            'localResults' => $localResults,
            'packagistResults' => $packagistResults,
            'sources' => array_map(
                static fn(int|string $label, int $count): array => ['label' => (string)$label, 'count' => $count],
                array_keys($counts),
                $counts
            ),
            'failures' => $failures,
        ];
    }

    /**
     * Composer takes a package from the first repository that has it. If this
     * one is not canonical, the following repositories are considered as well.
     *
     * @param list<array{packages: list<PackageInfo>, canonical: bool, only: list<string>, exclude: list<string>, ...}> $repositories
     * @return array<string, PackageInfo> The key is the name in lower case
     */
    private function resolveSources(array $repositories): array
    {
        $packages = [];
        $settled = [];
        foreach ($repositories as $repository) {
            foreach ($repository['packages'] as $package) {
                $name = strtolower($package->name);
                if (isset($settled[$name]) || !$this->isAllowed($name, $repository['only'], $repository['exclude'])) {
                    continue;
                }
                $packages[$name] = isset($packages[$name]) ? $packages[$name]->withOtherSource($package->source) : $package;
                if ($repository['canonical']) {
                    $settled[$name] = true;
                }
            }
        }

        return $packages;
    }

    /**
     * @param list<string> $only
     * @param list<string> $exclude
     */
    private function isAllowed(string $name, array $only, array $exclude): bool
    {
        $matches = static fn(string $pattern): bool => preg_match(
            '{^' . str_replace('\\*', '.*', preg_quote($pattern)) . '$}iD',
            $name
        ) === 1;

        return ($only === [] || array_filter($only, $matches) !== []) && array_filter($exclude, $matches) === [];
    }

    /**
     * The message is only logged, as it may contain internal addresses
     *
     * @return array{label: string, httpStatus: int|null}
     */
    private function reportFailure(string $label, SearchFailedException $exception): array
    {
        $this->logger->warning('{source} could not be searched', ['source' => $label, 'exception' => $exception]);

        return ['label' => $label, 'httpStatus' => $exception->httpStatus];
    }

    /**
     * Clear all search caches (Packagist + local repos)
     */
    public function clearCache(): void
    {
        $this->packagistService->clearCache();
        $this->cache->flushByTag('composer_repo');
        $this->cache->flushByTag('path_repo');
        $this->cache->flushByTag('vcs_repo');
    }

    /**
     * @param array{label: string, type: string, url: string, ...} $repository
     */
    private function createProvider(array $repository): ?PackageSearchProviderInterface
    {
        ['label' => $label, 'type' => $type, 'url' => $url] = $repository;
        if ($url === '') {
            return null;
        }

        return match ($type) {
            'composer' => new ComposerRepoSearchProvider($label, $url, $this->repositoryClient, $this->cache, $this->logger),
            'path' => new PathRepoSearchProvider($label, $url, Environment::getProjectPath(), $this->cache),
            'vcs' => new VcsRepoSearchProvider($label, $url),
            default => null,
        };
    }
}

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
     * @return array{
     *   localResults: list<PackageInfo>,
     *   packagistResults: array{packages: list<PackageInfo>, total: int, page: int, perPage: int, totalPages: int},
     *   sources: list<array{identifier: string, label: string, type: string, count: int}>,
     *   failures: list<array{label: string, httpStatus: int|null}>
     * }
     */
    public function search(string $query, int $page = 1, bool $extensionsOnly = false): array
    {
        $localResults = [];
        $sources = [];
        $failures = [];
        foreach ($this->createProviders() as $provider) {
            try {
                $results = $provider->search($query);
            } catch (SearchFailedException $e) {
                $failures[] = $this->reportFailure($provider->getLabel(), $e);
                continue;
            }
            if ($extensionsOnly) {
                // Some repositories don't provide the type, keep those packages.
                $results = array_values(array_filter(
                    $results,
                    static fn(PackageInfo $package): bool => in_array($package->type, ['', self::EXTENSION_TYPE], true)
                ));
            }
            if ($results !== []) {
                array_push($localResults, ...$results);
                $sources[] = [
                    'identifier' => $provider->getIdentifier(),
                    'label' => $provider->getLabel(),
                    'type' => 'local',
                    'count' => count($results),
                ];
            }
        }

        try {
            $packagistResults = $this->packagistService->search($query, $page, $extensionsOnly ? self::EXTENSION_TYPE : '');
        } catch (SearchFailedException $e) {
            $failures[] = $this->reportFailure(self::PACKAGIST_LABEL, $e);
            $packagistResults = ['packages' => [], 'total' => 0, 'page' => $page, 'perPage' => PackagistService::PER_PAGE, 'totalPages' => 0];
        }
        if ($packagistResults['total'] > 0) {
            $sources[] = [
                'identifier' => 'packagist',
                'label' => self::PACKAGIST_LABEL,
                'type' => 'packagist',
                'count' => $packagistResults['total'],
            ];
        }

        return [
            'localResults' => $localResults,
            'packagistResults' => $packagistResults,
            'sources' => $sources,
            'failures' => $failures,
        ];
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
     * Create search providers for all configured non-Packagist repositories
     *
     * @return list<PackageSearchProviderInterface>
     */
    private function createProviders(): array
    {
        $repos = $this->repositoryService->listRepositories();
        $providers = [];

        foreach ($repos as $repo) {
            $name = $repo['name'] ?? '';
            $type = $repo['type'] ?? '';
            $url = $repo['url'] ?? '';

            if ($name === '' || $url === '') {
                continue;
            }

            $provider = match ($type) {
                'composer' => new ComposerRepoSearchProvider(
                    $name,
                    $url,
                    $this->repositoryClient,
                    $this->cache,
                    $this->logger,
                ),
                'path' => new PathRepoSearchProvider(
                    $name,
                    $url,
                    Environment::getProjectPath(),
                    $this->cache,
                ),
                'vcs' => new VcsRepoSearchProvider(
                    $name,
                    $url,
                ),
                default => null,
            };

            if ($provider !== null) {
                $providers[] = $provider;
            }
        }

        return $providers;
    }
}

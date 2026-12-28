<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Composer\Semver\VersionParser;
use Ochorocho\PackageManager\Dto\PackageInfo;
use Ochorocho\PackageManager\Exception\SearchFailedException;
use Ochorocho\PackageManager\Http\RepositoryClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * Service for searching and retrieving packages from Packagist
 *
 * Results are cached to reduce API calls and improve response times.
 */
class PackagistService
{
    private const PACKAGIST_SEARCH_URL = 'https://packagist.org/search.json';
    private const PACKAGIST_PACKAGE_URL = 'https://packagist.org/packages/%s.json';
    private const CACHE_TTL = 3600; // 1 hour
    public const PER_PAGE = 15;
    /** Packagist returns no more results of a search, even if "total" is higher. */
    public const MAX_RESULTS = 300;
    private const MAX_PER_PAGE = 100;
    private const TIMEOUT = 10;

    public function __construct(
        private readonly RequestFactory $requestFactory,
        #[Autowire(service: 'cache.package_manager')]
        private readonly FrontendInterface $cache,
        private readonly RepositoryService $repositoryService,
    ) {}

    /**
     * Search for packages on Packagist
     *
     * @return array{
     *     packages: list<PackageInfo>,
     *     total: int,
     *     page: int,
     *     perPage: int,
     *     totalPages: int,
     *     isLimited: bool
     * }
     * @throws SearchFailedException
     */
    public function search(string $query, int $page = 1, string $type = ''): array
    {
        $page = max(1, $page);
        // Not "search", which older versions used for another format.
        $data = $this->requestSearch('results', $query, $page, self::PER_PAGE, $type);

        return $this->createSearchResult($data['packages'], $data['total'], $page);
    }

    /**
     * All results Packagist returns, by relevance. "isLimited" tells whether there are more.
     *
     * @return array{packages: list<PackageInfo>, total: int, page: int, perPage: int, totalPages: int, isLimited: bool}
     * @throws SearchFailedException
     */
    public function searchAll(string $query, string $type = ''): array
    {
        $packages = [];
        $page = 0;
        do {
            $page++;
            $data = $this->requestSearch('all', $query, $page, self::MAX_PER_PAGE, $type);
            foreach ($data['packages'] as $package) {
                // The order can change between two requests.
                $packages[$package->name] ??= $package;
            }
        } while ($page * self::MAX_PER_PAGE < min($data['total'], self::MAX_RESULTS));

        return $this->createSearchResult(array_values($packages), $data['total'], 1);
    }

    /**
     * @return array{packages: list<PackageInfo>, total: int}
     * @throws SearchFailedException
     */
    private function requestSearch(string $cacheType, string $query, int $page, int $perPage, string $type): array
    {
        $data = $this->repositoryService->isPackagistEnabled() ? $this->getCached(
            $this->buildCacheKey($cacheType, $query, (string)$page, $type),
            'packagist_search',
            self::PACKAGIST_SEARCH_URL . '?' . http_build_query([
                'q' => $query,
                'per_page' => $perPage,
                'page' => $page,
                ...($type !== '' ? ['type' => $type] : []),
            ])
        ) : [];

        return [
            'packages' => array_map(PackageInfo::fromPackagistSearch(...), array_values((array)($data['results'] ?? []))),
            'total' => (int)($data['total'] ?? 0),
        ];
    }

    /**
     * @param list<PackageInfo> $packages
     * @return array{packages: list<PackageInfo>, total: int, page: int, perPage: int, totalPages: int, isLimited: bool}
     */
    private function createSearchResult(array $packages, int $total, int $page): array
    {
        return [
            'packages' => $packages,
            'total' => $total,
            'page' => $page,
            'perPage' => self::PER_PAGE,
            'totalPages' => (int)ceil(min($total, self::MAX_RESULTS) / self::PER_PAGE),
            'isLimited' => $total > self::MAX_RESULTS,
        ];
    }

    /**
     * Get suggested packages of the latest stable version
     *
     * @return array<string, string> Package name => description
     * @throws SearchFailedException
     */
    public function getPackageSuggestions(string $packageName): array
    {
        return $this->getPackage($packageName)['suggestions'] ?? [];
    }

    /**
     * Get all versions with their PHP and TYPO3 requirements, releases first
     *
     * @return array<string, array{version: string, time: string, php: string, typo3: string, extensions: array<string, string>}>
     * @throws SearchFailedException
     */
    public function getPackageVersions(string $packageName): array
    {
        return $this->getPackage($packageName)['versions'] ?? [];
    }

    /**
     * Only what is needed is cached, some answers have several megabytes.
     *
     * @return array<string, mixed>
     */
    private function getPackage(string $packageName): array
    {
        return $this->getCached(
            // Not "package", which older versions used for another format.
            $this->buildCacheKey('details', $packageName),
            'packagist_package',
            sprintf(self::PACKAGIST_PACKAGE_URL, $packageName),
            function (array $data): array {
                $allVersions = array_filter((array)($data['package']['versions'] ?? []), is_array(...));
                $stable = array_filter($allVersions, static fn(string|int $version): bool => VersionParser::parseStability((string)$version) !== 'dev', ARRAY_FILTER_USE_KEY);
                $versions = [];
                foreach ($stable + $allVersions as $version => $versionData) {
                    $versions[$version] = [
                        'version' => (string)$version,
                        'time' => $versionData['time'] ?? '',
                        'php' => $versionData['require']['php'] ?? '',
                        'typo3' => $this->extractTypo3Requirement($versionData['require'] ?? []),
                        'extensions' => array_filter(
                            (array)($versionData['require'] ?? []),
                            static fn(string $name): bool => str_starts_with($name, 'typo3/cms-'),
                            ARRAY_FILTER_USE_KEY
                        ),
                    ];
                }

                return ['versions' => $versions, 'suggestions' => (array)(reset($stable)['suggest'] ?? [])];
            }
        );
    }

    /**
     * Failed requests are not cached
     *
     * @param (callable(array<string, mixed>): array<string, mixed>)|null $reduce
     * @return array<string, mixed>
     * @throws SearchFailedException
     */
    private function getCached(string $identifier, string $tag, string $url, ?callable $reduce = null): array
    {
        $cached = $this->cache->get($identifier);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = $this->requestFactory->request($url, 'GET', [
                'timeout' => self::TIMEOUT,
                'http_errors' => false,
                'headers' => ['Accept' => 'application/json', 'User-Agent' => RepositoryClient::USER_AGENT],
            ]);
            $body = (string)$response->getBody();
        } catch (\Throwable $e) {
            throw new SearchFailedException('packagist.org can not be reached: ' . $e->getMessage(), 1798332004, null, $e);
        }
        $data = $response->getStatusCode() === 200 ? json_decode($body, true) : null;
        if (!is_array($data)) {
            throw new SearchFailedException(
                sprintf('Unexpected answer with status %d from %s', $response->getStatusCode(), $url),
                1798332005,
                $response->getStatusCode() === 200 ? null : $response->getStatusCode()
            );
        }
        $data = $reduce === null ? $data : $reduce($data);
        $this->cache->set($identifier, $data, [$tag], self::CACHE_TTL);

        return $data;
    }

    /**
     * Extract TYPO3 Core requirement from require array
     *
     * @param array<string, string> $require
     */
    private function extractTypo3Requirement(array $require): string
    {
        foreach ($require as $package => $version) {
            if (str_starts_with($package, 'typo3/cms-core')) {
                return $version;
            }
        }
        return '';
    }

    /**
     * Clear all cached Packagist data
     */
    public function clearCache(): void
    {
        $this->cache->flushByTag('packagist_search');
        $this->cache->flushByTag('packagist_package');
    }

    private function buildCacheKey(string $type, string ...$parts): string
    {
        return 'packagist_' . $type . '_' . md5(implode('_', $parts));
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\PackageInfo;
use Psr\Log\LoggerInterface;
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
    private const PER_PAGE = 15;
    private const MAX_VERSIONS = 20;
    private const TIMEOUT = 10;

    public function __construct(
        private readonly RequestFactory $requestFactory,
        #[Autowire(service: 'cache.package_manager')]
        private readonly FrontendInterface $cache,
        private readonly LoggerInterface $logger,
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
     *     totalPages: int
     * }
     */
    public function search(string $query, int $page = 1, string $type = ''): array
    {
        $page = max(1, $page);
        $data = $this->repositoryService->isPackagistEnabled() ? $this->getCached(
            // Not "search", which older versions used for another format.
            $this->buildCacheKey('results', $query, (string)$page, $type),
            'packagist_search',
            self::PACKAGIST_SEARCH_URL . '?' . http_build_query([
                'q' => $query,
                'per_page' => self::PER_PAGE,
                'page' => $page,
                ...($type !== '' ? ['type' => $type] : []),
            ])
        ) : [];
        $total = (int)($data['total'] ?? 0);

        return [
            'packages' => array_map(PackageInfo::fromPackagistSearch(...), array_values((array)($data['results'] ?? []))),
            'total' => $total,
            'page' => $page,
            'perPage' => self::PER_PAGE,
            'totalPages' => (int)ceil($total / self::PER_PAGE),
        ];
    }

    /**
     * Get suggested packages of the latest stable version
     *
     * @return array<string, string> Package name => description
     */
    public function getPackageSuggestions(string $packageName): array
    {
        return $this->getPackage($packageName)['suggestions'] ?? [];
    }

    /**
     * Get the most recent versions with their PHP and TYPO3 requirements
     *
     * @return array<string, array{version: string, time: string, php: string, typo3: string}>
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
            $this->buildCacheKey('package', $packageName),
            'packagist_package',
            sprintf(self::PACKAGIST_PACKAGE_URL, $packageName),
            function (array $data): array {
                $allVersions = array_filter((array)($data['package']['versions'] ?? []), is_array(...));
                $stable = array_filter($allVersions, static fn(string|int $version): bool => !str_starts_with((string)$version, 'dev-'), ARRAY_FILTER_USE_KEY);
                $versions = [];
                foreach (array_slice($allVersions, 0, self::MAX_VERSIONS, true) as $version => $versionData) {
                    $versions[$version] = [
                        'version' => (string)$version,
                        'time' => $versionData['time'] ?? '',
                        'php' => $versionData['require']['php'] ?? '',
                        'typo3' => $this->extractTypo3Requirement($versionData['require'] ?? []),
                    ];
                }

                return ['versions' => $versions, 'suggestions' => (array)(reset($stable)['suggest'] ?? [])];
            }
        );
    }

    /**
     * Failed requests are logged and not cached
     *
     * @param (callable(array<string, mixed>): array<string, mixed>)|null $reduce
     * @return array<string, mixed> Empty if the request failed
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
                'headers' => ['Accept' => 'application/json', 'User-Agent' => 'TYPO3-PackageManager/1.0'],
            ]);
            $data = json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->logger->error('Packagist API error', ['exception' => $e, 'url' => $url]);
            return [];
        }
        if ($response->getStatusCode() !== 200 || !is_array($data)) {
            $this->logger->warning('Unexpected answer of the Packagist API', ['status' => $response->getStatusCode(), 'url' => $url]);
            return [];
        }
        $data = $reduce === null ? $data : $reduce($data);
        $this->cache->set($identifier, $data, [$tag], self::CACHE_TTL);

        return $data;
    }

    /**
     * Extract TYPO3 Core requirement from require array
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

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Search;

use Ochorocho\PackageManager\Dto\PackageInfo;
use Ochorocho\PackageManager\Exception\SearchFailedException;
use Ochorocho\PackageManager\Http\RepositoryClient;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * Search provider for Composer-type repositories (Satis, GitLab, Private Packagist)
 *
 * Supports two repository formats:
 * 1. Inline packages: packages.json contains all package data directly in "packages" key
 * 2. Lazy-loading (Composer v2): packages.json has empty "packages" with "provider-includes"
 *    and/or "metadata-url" — used by GitLab Package Registry, Private Packagist, etc.
 *
 * For lazy-loading repos, fetches the provider list to discover package names,
 * then fetches p2/ metadata for each package to get descriptions and versions.
 */
class ComposerRepoSearchProvider extends CachedSearchProvider
{
    private const LIFETIME = 3600; // 1 hour

    public function __construct(
        string $name,
        string $url,
        private readonly RepositoryClient $client,
        FrontendInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct($name, $url, $cache);
    }

    protected function getType(): string
    {
        return 'composer';
    }

    protected function getLifetime(): int
    {
        return self::LIFETIME;
    }

    protected function loadPackages(): array
    {
        $data = $this->fetchJson($this->resolvePackagesJsonUrl());

        // Inline packages (Satis)
        $packages = $data['packages'] ?? [];
        if (is_array($packages) && $packages !== []) {
            return $this->parseInlinePackages($packages);
        }
        // Lists of names (Composer v1, GitLab)
        if (is_array($data['provider-includes'] ?? null)) {
            return $this->fetchViaProviderIncludes($data);
        }
        if (is_string($data['metadata-url'] ?? null)) {
            if (!is_array($data['available-packages'] ?? null)) {
                throw new SearchFailedException('The repository does not list its packages', 1798332001);
            }
            return $this->fetchViaMetadataUrl($data['metadata-url'], $data['available-packages']);
        }

        return [];
    }

    /**
     * Parse inline packages from the "packages" key (Satis-style)
     *
     * Format: { "vendor/name": { "version": { ...metadata } } }
     *
     * @param array<mixed> $packagesData
     * @return list<PackageInfo>
     */
    private function parseInlinePackages(array $packagesData): array
    {
        $packages = [];
        foreach ($packagesData as $packageName => $versions) {
            if (!is_array($versions)) {
                continue;
            }

            $latestVersion = $this->findLatestStableVersion($versions);
            if ($latestVersion === null) {
                continue;
            }

            if (($latestVersion['name'] ?? '') === '') {
                $latestVersion['name'] = (string)$packageName;
            }

            $packages[] = PackageInfo::fromComposerRepo($latestVersion, $this->name);
        }

        return $packages;
    }

    /**
     * Fetch packages via provider-includes (Composer v1 / GitLab format)
     *
     * Flow:
     * 1. packages.json has "provider-includes": { "p/%hash%.json": { "sha256": "..." } }
     * 2. Fetch each provider file → get list of package names
     * 3. Use metadata-url (p2/%package%.json) to fetch metadata per package
     *
     * @param array<mixed> $rootData
     * @return list<PackageInfo>
     */
    private function fetchViaProviderIncludes(array $rootData): array
    {
        $baseUrl = $this->resolveBaseUrl();
        $providerIncludes = $rootData['provider-includes'] ?? [];
        $metadataUrl = $rootData['metadata-url'] ?? null;

        // Step 1: Fetch provider files to get all package names
        $packageNames = [];
        foreach ($providerIncludes as $urlTemplate => $hashData) {
            $sha = $hashData['sha256'] ?? '';
            $providerUrl = $baseUrl . '/' . str_replace('%hash%', $sha, $urlTemplate);

            $providers = $this->fetchJson($providerUrl)['providers'] ?? [];
            if (is_array($providers)) {
                foreach (array_keys($providers) as $name) {
                    $packageNames[] = (string)$name;
                }
            }
        }

        if ($packageNames === []) {
            return [];
        }

        // Step 2: Fetch metadata for each package via metadata-url (p2/)
        if (is_string($metadataUrl)) {
            return $this->fetchPackageMetadata($packageNames, $metadataUrl, $baseUrl);
        }

        // Fallback: return packages with names only (no metadata-url available)
        return array_map(fn(string $name): PackageInfo => PackageInfo::named($name, $this->name), $packageNames);
    }

    /**
     * Fetch packages via metadata-url with an available-packages list
     *
     * Some repos provide "available-packages" alongside "metadata-url"
     *
     * @param list<string> $packageNames
     * @return list<PackageInfo>
     */
    private function fetchViaMetadataUrl(string $metadataUrl, array $packageNames): array
    {
        $baseUrl = $this->resolveBaseUrl();
        $names = array_filter($packageNames, 'is_string');

        if ($names === []) {
            return [];
        }

        return $this->fetchPackageMetadata($names, $metadataUrl, $baseUrl);
    }

    /**
     * Fetch p2/ metadata for each package name
     *
     * @param list<string> $packageNames
     * @return list<PackageInfo>
     */
    private function fetchPackageMetadata(array $packageNames, string $metadataUrlTemplate, string $baseUrl): array
    {
        $packages = [];

        foreach ($packageNames as $packageName) {
            // Build the metadata URL: replace %package% placeholder
            $metadataUrl = str_replace('%package%', $packageName, $metadataUrlTemplate);

            // Handle relative URLs
            if (!str_starts_with($metadataUrl, 'http')) {
                $metadataUrl = $baseUrl . '/' . ltrim($metadataUrl, '/');
            }

            // p2/ response format: { "packages": { "vendor/name": { "version": {...}, ... } } }
            $pkgVersions = $this->fetchMetadata($metadataUrl)['packages'][$packageName] ?? [];
            if (!is_array($pkgVersions) || $pkgVersions === []) {
                $packages[] = PackageInfo::named($packageName, $this->name);
                continue;
            }

            $latestVersion = $this->findLatestStableVersion($pkgVersions);
            if ($latestVersion === null) {
                continue;
            }

            if (($latestVersion['name'] ?? '') === '') {
                $latestVersion['name'] = $packageName;
            }

            $packages[] = PackageInfo::fromComposerRepo($latestVersion, $this->name);
        }

        return $packages;
    }

    /**
     * Find the latest stable version from a versions array
     *
     * @param array<string, mixed> $versions
     * @return array<string, mixed>|null
     */
    private function findLatestStableVersion(array $versions): ?array
    {
        // First pass: find a non-dev version
        foreach ($versions as $versionKey => $versionData) {
            if (!is_array($versionData)) {
                continue;
            }
            $versionString = (string)($versionData['version'] ?? $versionKey);
            if (!str_starts_with($versionString, 'dev-')) {
                return $versionData;
            }
        }

        // Second pass: accept any version (including dev)
        foreach ($versions as $versionData) {
            if (is_array($versionData)) {
                return $versionData;
            }
        }

        return null;
    }

    /**
     * A package without metadata is still found by its name
     *
     * @return array<mixed>
     */
    private function fetchMetadata(string $url): array
    {
        try {
            return $this->fetchJson($url);
        } catch (SearchFailedException $e) {
            $this->logger->warning('Metadata of a package could not be read', ['exception' => $e, 'repository' => $this->name]);
            return [];
        }
    }

    /**
     * Fetch JSON from a URL, with credentials if there are some for its host
     *
     * @return array<mixed>
     * @throws SearchFailedException
     */
    private function fetchJson(string $url): array
    {
        try {
            $response = $this->client->get($url);
            $body = (string)$response->getBody();
        } catch (\Throwable $e) {
            throw new SearchFailedException('The repository can not be reached: ' . $e->getMessage(), 1798332002, null, $e);
        }
        $data = $response->getStatusCode() === 200 ? json_decode($body, true) : null;
        if (!is_array($data)) {
            throw new SearchFailedException(
                sprintf('Unexpected answer with status %d from %s', $response->getStatusCode(), $url),
                1798332003,
                $response->getStatusCode() === 200 ? null : $response->getStatusCode()
            );
        }

        return $data;
    }

    /**
     * Resolve the packages.json URL from the configured repository URL
     *
     * The URL in composer.json may point directly to packages.json
     * or may be a base URL that needs packages.json appended.
     */
    private function resolvePackagesJsonUrl(): string
    {
        $url = rtrim($this->url, '/');

        if (str_ends_with($url, '/packages.json') || str_ends_with($url, '.json')) {
            return $url;
        }

        return $url . '/packages.json';
    }

    /**
     * Resolve the base URL for building provider/metadata URLs
     *
     * Given a configured URL like:
     *   https://source.b13.run/api/v4/group/5/-/packages/composer/packages.json
     * Returns:
     *   https://source.b13.run
     *
     * Provider-includes and metadata-url paths from GitLab are absolute paths
     * starting with /api/v4/..., so we need just the scheme + host.
     */
    private function resolveBaseUrl(): string
    {
        $parsed = parse_url($this->url);
        $scheme = $parsed['scheme'] ?? 'https';
        $host = $parsed['host'] ?? '';
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';

        return $scheme . '://' . $host . $port;
    }
}

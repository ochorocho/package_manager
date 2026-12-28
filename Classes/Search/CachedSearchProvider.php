<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Search;

use Ochorocho\PackageManager\Dto\PackageInfo;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * Searches in the names and descriptions of all packages of a repository,
 * which are cached
 */
abstract class CachedSearchProvider implements PackageSearchProviderInterface
{
    public function __construct(
        protected readonly string $name,
        protected readonly string $url,
        private readonly FrontendInterface $cache,
    ) {}

    /**
     * Type of the repository in composer.json
     */
    abstract protected function getType(): string;

    abstract protected function getLifetime(): int;

    /**
     * @return list<PackageInfo>
     */
    abstract protected function loadPackages(): array;

    public function getIdentifier(): string
    {
        return $this->getType() . '_' . $this->name;
    }

    public function getLabel(): string
    {
        return $this->name;
    }

    public function search(string $query): array
    {
        $query = mb_strtolower($query);

        return array_values(array_filter(
            $this->getAllPackages(),
            static fn(PackageInfo $package): bool => str_contains(mb_strtolower($package->name . "\n" . $package->description), $query),
        ));
    }

    /**
     * @return list<PackageInfo>
     */
    private function getAllPackages(): array
    {
        // Not "_repo_", which older versions used for another format.
        $identifier = $this->getType() . '_packages_' . md5($this->name . '_' . $this->url);
        $cached = $this->cache->get($identifier);
        if (is_array($cached)) {
            return $cached;
        }

        $packages = $this->loadPackages();
        $this->cache->set($identifier, $packages, [$this->getType() . '_repo'], $this->getLifetime());

        return $packages;
    }
}

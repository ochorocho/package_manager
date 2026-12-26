<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Search;

use Ochorocho\PackageManager\Dto\PackageInfo;
use Ochorocho\PackageManager\File\JsonFile;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * Search provider for path-type repositories
 *
 * Scans local directories matching the path pattern for composer.json files,
 * then filters by the search query. Results are cached with a short TTL
 * since the filesystem can change during development.
 */
class PathRepoSearchProvider extends CachedSearchProvider
{
    private const LIFETIME = 300; // 5 minutes

    public function __construct(
        string $name,
        string $url,
        private readonly string $projectPath,
        FrontendInterface $cache,
    ) {
        parent::__construct($name, $url, $cache);
    }

    protected function getType(): string
    {
        return 'path';
    }

    protected function getLifetime(): int
    {
        return self::LIFETIME;
    }

    /**
     * The URL may contain wildcards, such as "packages/*"
     */
    protected function loadPackages(): array
    {
        $packages = [];
        $files = glob($this->projectPath . '/' . rtrim($this->url, '/') . '/composer.json');
        foreach ($files === false ? [] : $files as $file) {
            $data = (new JsonFile($file))->read();
            if (is_string($data['name'] ?? null) && $data['name'] !== '') {
                $packages[] = PackageInfo::fromLocalComposerJson($data, $this->name);
            }
        }

        return $packages;
    }
}

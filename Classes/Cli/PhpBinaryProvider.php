<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Cli;

use Ochorocho\PackageManager\Service\Labels;
use Ochorocho\PhpCliDetector\PhpCliDetector;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * Provides the PHP binary for CLI processes: the configured one, or the one
 * matching the PHP version of the web request.
 */
class PhpBinaryProvider
{
    private const CACHE_TAG = 'php_binary';
    private const CACHE_TTL = 86400;

    private ?PhpBinary $phpBinary = null;

    public function __construct(
        private readonly PhpCliDetector $detector,
        private readonly ExtensionConfiguration $extensionConfiguration,
        #[Autowire(service: 'cache.package_manager')]
        private readonly FrontendInterface $cache,
        private readonly Labels $labels,
    ) {}

    public function get(): PhpBinary
    {
        return $this->phpBinary ??= $this->load();
    }

    public function clearCache(): void
    {
        $this->phpBinary = null;
        $this->cache->flushByTag(self::CACHE_TAG);
    }

    private function load(): PhpBinary
    {
        $configuredPath = $this->getConfiguredPath();
        $webVersion = $this->detector->getFpmVersion();
        // A new web PHP version or another setting leads to a new identifier.
        $identifier = 'php_binary_' . hash('sha256', $webVersion . '|' . PHP_BINDIR . '|' . $configuredPath);

        $cached = $this->cache->get($identifier);
        if (is_array($cached)) {
            /** @var array{path: ?string, version: ?string, isCgi: bool, isConfigured: bool, matchesWebVersion: bool, error: ?string} $cached */
            return new PhpBinary(...$cached);
        }

        $phpBinary = $configuredPath !== ''
            ? $this->validateConfiguredPath($configuredPath, $webVersion)
            : $this->detect();

        // Failures aren't cached: a fix on the server has to work right away.
        if ($phpBinary->isUsable()) {
            $this->cache->set($identifier, $phpBinary->toArray(), [self::CACHE_TAG], self::CACHE_TTL);
        }

        return $phpBinary;
    }

    private function validateConfiguredPath(string $path, string $webVersion): PhpBinary
    {
        if (!str_starts_with($path, '/')) {
            return PhpBinary::unusable(
                $this->labels->get('phpBinary.error.notAbsolute', $path),
                true
            );
        }

        $validation = $this->detector->validateBinaryWithDetails($path);
        if (!$validation->valid && !$validation->isCgi()) {
            return PhpBinary::unusable(
                $this->labels->get('phpBinary.error.invalid', rtrim($validation->error ?? $path, '.')),
                true
            );
        }

        return new PhpBinary(
            path: $path,
            version: $validation->version,
            isCgi: $validation->isCgi(),
            isConfigured: true,
            matchesWebVersion: $this->detector->versionsMatch($webVersion, $validation->version ?? ''),
        );
    }

    private function detect(): PhpBinary
    {
        $detection = $this->detector->detect();

        if ($detection->cliBinary !== null && !$detection->mismatch) {
            return new PhpBinary($detection->cliBinary, $detection->cliVersion);
        }
        if ($detection->cgiBinary !== null) {
            return new PhpBinary($detection->cgiBinary, $detection->fpmVersion, isCgi: true);
        }

        $available = array_map(
            static fn(array $binary): string => sprintf('%s (%s)', $binary['path'], $binary['version']),
            $detection->availableVersions
        );

        return PhpBinary::unusable(
            $available === []
                ? $this->labels->get('phpBinary.error.notFound', $detection->fpmVersion)
                : $this->labels->get('phpBinary.error.otherFound', $detection->fpmVersion, implode(', ', $available))
        );
    }

    private function getConfiguredPath(): string
    {
        try {
            $configuration = $this->extensionConfiguration->get('package_manager');
        } catch (\Exception) {
            // Extension configuration might not exist yet
            return '';
        }
        $path = is_array($configuration) ? ($configuration['phpBinary'] ?? '') : '';
        return is_string($path) ? trim($path) : '';
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\PhpBinary;
use Ochorocho\PackageManager\Exception\PhpBinaryException;
use Ochorocho\PhpCliDetector\PhpCliDetector;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;

/**
 * Finds the PHP binary that matches the PHP version of the backend
 *
 * On many hosts `php` is another version than the one serving web requests.
 */
class PhpBinaryService
{
    private const CACHE_TAG = 'php_binary';
    private const CACHE_LIFETIME = 86400;

    public function __construct(
        private readonly PhpCliDetector $detector,
        private readonly ExtensionConfiguration $extensionConfiguration,
        #[Autowire(service: 'cache.package_manager')]
        private readonly FrontendInterface $cache,
    ) {}

    /**
     * @throws PhpBinaryException
     */
    public function getBinary(): PhpBinary
    {
        $configuredPath = $this->getConfiguredPath();
        // The key changes with the web PHP version and the setting
        $identifier = 'php_binary_' . hash('sha256', PHP_VERSION . '|' . PHP_BINDIR . '|' . $configuredPath);

        $cached = $this->cache->get($identifier);
        if (is_array($cached) && @is_executable((string)$cached['path'])) {
            return new PhpBinary($cached['path'], $cached['version'], $cached['isCgi'], $cached['isConfigured']);
        }

        $binary = $configuredPath !== '' ? $this->validateConfigured($configuredPath) : $this->detect();
        $this->cache->set($identifier, [
            'path' => $binary->path,
            'version' => $binary->version,
            'isCgi' => $binary->isCgi,
            'isConfigured' => $binary->isConfigured,
        ], [self::CACHE_TAG], self::CACHE_LIFETIME);

        return $binary;
    }

    public function clearCache(): void
    {
        $this->cache->flushByTag(self::CACHE_TAG);
    }

    private function validateConfigured(string $path): PhpBinary
    {
        $result = $this->detector->validateBinaryWithDetails($path);
        if ((!$result->valid && !$result->isCgi()) || $result->version === null) {
            throw PhpBinaryException::invalidSetting($path, $result->error ?? 'Unknown error');
        }

        return new PhpBinary($path, $result->version, $result->isCgi(), true);
    }

    private function detect(): PhpBinary
    {
        $result = $this->detector->detect();
        if (!$result->mismatch && $result->cliBinary !== null && $result->cliVersion !== null) {
            return new PhpBinary($result->cliBinary, $result->cliVersion);
        }
        if ($result->cgiBinary !== null) {
            $version = $this->detector->validateBinaryWithDetails($result->cgiBinary)->version;
            return new PhpBinary($result->cgiBinary, $version ?? $result->fpmVersion, true);
        }

        throw PhpBinaryException::notFound();
    }

    private function getConfiguredPath(): string
    {
        try {
            $configuration = $this->extensionConfiguration->get('package_manager');
        } catch (\Exception) {
            // The extension has no configuration yet
            return '';
        }
        $path = is_array($configuration) ? ($configuration['phpBinary'] ?? '') : '';

        return is_string($path) ? trim($path) : '';
    }
}

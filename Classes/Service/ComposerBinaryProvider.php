<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Cli\CliRunner;
use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Symfony\Component\Process\ExecutableFinder;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Finds the Composer binary, or downloads it if there is none
 */
class ComposerBinaryProvider
{
    private const DOWNLOAD_URL = 'https://getcomposer.org/download/latest-stable/composer.phar';
    private const CHECKSUM_URL = 'https://getcomposer.org/download/latest-stable/composer.phar.sha256sum';

    private ?string $path = null;

    public function __construct(
        private readonly RequestFactory $requestFactory,
    ) {}

    /**
     * Resolution order:
     * 1. composer in PATH, unless it is a shell wrapper
     * 2. composer.phar in project root
     * 3. composer.phar in bin-dir
     * 4. Download composer.phar to bin-dir (with SHA-256 verification)
     *
     * @throws ComposerNotFoundException
     */
    public function getPath(): string
    {
        return $this->path ??= $this->find() ?? $this->download($this->getBinDir() . '/composer.phar');
    }

    public function isAvailable(): bool
    {
        try {
            $this->getPath();
            return true;
        } catch (ComposerNotFoundException) {
            return false;
        }
    }

    public function getResolutionMethod(): string
    {
        $path = $this->getPath();
        if ($path === Environment::getProjectPath() . '/composer.phar') {
            return 'Project root (composer.phar)';
        }
        if (str_starts_with($path, $this->getBinDir() . '/')) {
            return 'Bin directory (composer.phar)';
        }
        return 'System PATH';
    }

    public function getBinDir(): string
    {
        $projectPath = Environment::getProjectPath();
        $composerJson = $projectPath . '/composer.json';

        if (is_file($composerJson)) {
            $data = json_decode((string)file_get_contents($composerJson), true);
            if (is_array($data) && is_string($data['config']['bin-dir'] ?? null)) {
                return $projectPath . '/' . $data['config']['bin-dir'];
            }
        }

        return $projectPath . '/vendor/bin';
    }

    private function find(): ?string
    {
        $candidates = [
            (new ExecutableFinder())->find('composer'),
            Environment::getProjectPath() . '/composer.phar',
            $this->getBinDir() . '/composer.phar',
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== null && CliRunner::isPhpScript($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * @throws ComposerNotFoundException
     */
    private function download(string $targetPath): string
    {
        $phar = $this->fetch(self::DOWNLOAD_URL, 60);
        // Format: "<hash>  composer.phar"
        $expectedHash = explode(' ', trim($this->fetch(self::CHECKSUM_URL, 30)))[0];

        if (!hash_equals($expectedHash, hash('sha256', $phar))) {
            throw new ComposerNotFoundException('SHA-256 verification failed for downloaded composer.phar', 1700000002);
        }

        GeneralUtility::mkdir_deep(dirname($targetPath));
        if (file_put_contents($targetPath, $phar) === false) {
            throw new ComposerNotFoundException('Failed to write composer.phar to ' . $targetPath, 1700000003);
        }
        chmod($targetPath, 0755);

        return $targetPath;
    }

    /**
     * @throws ComposerNotFoundException
     */
    private function fetch(string $url, int $timeout): string
    {
        try {
            $response = $this->requestFactory->request($url, 'GET', ['timeout' => $timeout]);
        } catch (\Throwable $e) {
            throw new ComposerNotFoundException(sprintf('Failed to download %s: %s', $url, $e->getMessage()), 1700000004, $e);
        }
        if ($response->getStatusCode() !== 200) {
            throw new ComposerNotFoundException(sprintf('Failed to download %s: HTTP %d', $url, $response->getStatusCode()), 1700000001);
        }
        return (string)$response->getBody();
    }
}

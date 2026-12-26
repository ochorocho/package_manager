<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Symfony\Component\Process\ExecutableFinder;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Finds the Composer script, and downloads it if there is none
 *
 * Only PHP scripts and PHARs are used: a `composer` that is a shell script or
 * a native binary can't be run with a specific PHP binary.
 */
class ComposerBinaryLocator
{
    private const COMPOSER_DOWNLOAD_URL = 'https://getcomposer.org/download/latest-stable/composer.phar';
    private const COMPOSER_SHA256_URL = 'https://getcomposer.org/download/latest-stable/composer.phar.sha256sum';

    private ?string $binaryPath = null;

    public function __construct(
        private readonly RequestFactory $requestFactory,
    ) {}

    /**
     * Looks in PATH, the project root and the bin-dir
     *
     * @throws ComposerNotFoundException
     */
    public function locate(): string
    {
        if ($this->binaryPath !== null) {
            return $this->binaryPath;
        }

        $pharInBinDir = $this->getBinDir() . '/composer.phar';
        $candidates = [
            $this->findInPath(),
            Environment::getProjectPath() . '/composer.phar',
            $pharInBinDir,
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== null && $this->isPhpScript($candidate)) {
                return $this->binaryPath = $candidate;
            }
        }

        $this->downloadComposer($pharInBinDir);
        return $this->binaryPath = $pharInBinDir;
    }

    protected function findInPath(): ?string
    {
        return (new ExecutableFinder())->find('composer');
    }

    private function isPhpScript(string $path): bool
    {
        $start = @is_file($path) ? @file_get_contents($path, false, null, 0, 4096) : false;

        return is_string($start) && preg_match('/^(?:#!.*php.*\R)?\s*<\?php/i', $start) === 1;
    }

    /**
     * Get the composer bin-dir
     */
    public function getBinDir(): string
    {
        $projectPath = Environment::getProjectPath();
        $composerJson = $projectPath . '/composer.json';

        if (file_exists($composerJson)) {
            $content = file_get_contents($composerJson);
            if ($content !== false) {
                $data = json_decode($content, true);
                if (is_array($data) && isset($data['config']['bin-dir'])) {
                    return $projectPath . '/' . $data['config']['bin-dir'];
                }
            }
        }

        // Default bin-dir
        return $projectPath . '/vendor/bin';
    }

    /**
     * Download composer.phar with SHA-256 verification
     *
     * @throws ComposerNotFoundException
     */
    private function downloadComposer(string $targetPath): void
    {
        $targetDir = dirname($targetPath);
        if (!is_dir($targetDir)) {
            GeneralUtility::mkdir_deep($targetDir);
        }

        try {
            // Download composer.phar
            $response = $this->requestFactory->request(self::COMPOSER_DOWNLOAD_URL, 'GET', [
                'timeout' => 60,
            ]);

            if ($response->getStatusCode() !== 200) {
                throw new ComposerNotFoundException(
                    'Failed to download composer.phar: HTTP ' . $response->getStatusCode(),
                    1700000001
                );
            }

            $pharContent = $response->getBody()->getContents();

            // Download and verify SHA-256
            $sha256Response = $this->requestFactory->request(self::COMPOSER_SHA256_URL, 'GET', [
                'timeout' => 30,
            ]);

            if ($sha256Response->getStatusCode() !== 200) {
                throw new ComposerNotFoundException(
                    'Failed to download the checksum of composer.phar: HTTP ' . $sha256Response->getStatusCode(),
                    1798300806
                );
            }
            // Format is "sha256hash  filename"
            $expectedHash = explode(' ', trim($sha256Response->getBody()->getContents()))[0];
            if (!hash_equals($expectedHash, hash('sha256', $pharContent))) {
                throw new ComposerNotFoundException(
                    'SHA-256 verification failed for downloaded composer.phar',
                    1700000002
                );
            }

            // Write the file
            if (file_put_contents($targetPath, $pharContent) === false) {
                throw new ComposerNotFoundException(
                    'Failed to write composer.phar to ' . $targetPath,
                    1700000003
                );
            }

            // Make executable
            chmod($targetPath, 0755);
        } catch (\Throwable $e) {
            if ($e instanceof ComposerNotFoundException) {
                throw $e;
            }
            throw new ComposerNotFoundException(
                'Failed to download composer: ' . $e->getMessage(),
                1700000004,
                $e
            );
        }
    }
}

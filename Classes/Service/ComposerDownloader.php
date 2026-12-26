<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Downloads composer.phar and verifies it like the installer of Composer:
 * the signature has to match a key that does not come from the same server.
 */
class ComposerDownloader
{
    private const HOST = 'https://getcomposer.org';

    /**
     * Key for releases, see https://composer.github.io/pubkeys.html
     */
    private const PUBLIC_KEY = <<<'KEY'
        -----BEGIN PUBLIC KEY-----
        MIICIjANBgkqhkiG9w0BAQEFAAOCAg8AMIICCgKCAgEA0Vi/2K6apCVj76nCnCl2
        MQUPdK+A9eqkYBacXo2wQBYmyVlXm2/n/ZsX6pCLYPQTHyr5jXbkQzBw8SKqPdlh
        vA7NpbMeNCz7wP/AobvUXM8xQuXKbMDTY2uZ4O7sM+PfGbptKPBGLe8Z8d2sUnTO
        bXtX6Lrj13wkRto7st/w/Yp33RHe9SlqkiiS4MsH1jBkcIkEHsRaveZzedUaxY0M
        mba0uPhGUInpPzEHwrYqBBEtWvP97t2vtfx8I5qv28kh0Y6t+jnjL1Urid2iuQZf
        noCMFIOu4vksK5HxJxxrN0GOmGmwVQjOOtxkwikNiotZGPR4KsVj8NnBrLX7oGuM
        nQvGciiu+KoC2r3HDBrpDeBVdOWxDzT5R4iI0KoLzFh2pKqwbY+obNPS2bj+2dgJ
        rV3V5Jjry42QOCBN3c88wU1PKftOLj2ECpewY6vnE478IipiEu7EAdK8Zwj2LmTr
        RKQUSa9k7ggBkYZWAeO/2Ag0ey3g2bg7eqk+sHEq5ynIXd5lhv6tC5PBdHlWipDK
        tl2IxiEnejnOmAzGVivE1YGduYBjN+mjxDVy8KGBrjnz1JPgAvgdwJ2dYw4Rsc/e
        TzCFWGk/HM6a4f0IzBWbJ5ot0PIi4amk07IotBXDWwqDiQTwyuGCym5EqWQ2BD95
        RGv89BPD+2DLnJysngsvVaUCAwEAAQ==
        -----END PUBLIC KEY-----
        KEY;

    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly ComposerBinaryProvider $binaryProvider,
        private readonly Labels $labels,
        private readonly string $publicKey = self::PUBLIC_KEY,
    ) {}

    /**
     * @return string Path of the file
     * @throws ComposerNotFoundException
     */
    public function download(): string
    {
        if (!extension_loaded('openssl')) {
            throw new ComposerNotFoundException($this->labels->get('error.composerDownload.openssl'), 1798330001);
        }

        $url = self::HOST . $this->findRelease();
        $phar = $this->fetch($url, 60);
        $signature = json_decode($this->fetch($url . '.sig', 30), true)['sha384'] ?? null;
        if (!is_string($signature)
            || openssl_verify($phar, (string)base64_decode($signature, true), $this->publicKey, OPENSSL_ALGO_SHA384) !== 1
        ) {
            throw new ComposerNotFoundException($this->labels->get('error.composerDownload.signature'), 1798330002);
        }

        $target = $this->binaryProvider->getDownloadPath();
        $this->write($target, $phar);

        return $target;
    }

    /**
     * @return string Path of the newest stable release for this PHP version
     */
    private function findRelease(): string
    {
        $releases = json_decode($this->fetch(self::HOST . '/versions', 30), true)['stable'] ?? [];
        foreach (is_array($releases) ? $releases : [] as $release) {
            $path = $release['path'] ?? '';
            if (($release['min-php'] ?? PHP_INT_MAX) <= PHP_VERSION_ID && preg_match('#^/download/[\w.-]+/composer\.phar$#D', $path) === 1) {
                return $path;
            }
        }

        throw new ComposerNotFoundException($this->labels->get('error.composerDownload.release', PHP_VERSION), 1798330003);
    }

    private function write(string $target, string $content): void
    {
        $directory = dirname($target);
        try {
            GeneralUtility::mkdir_deep($directory);
        } catch (\RuntimeException $e) {
            throw new ComposerNotFoundException($this->labels->get('error.composerDownload.write', $target), 1798330008, $e);
        }
        $temporaryFile = is_writable($directory) ? tempnam($directory, '.composer') : false;
        if ($temporaryFile === false
            || file_put_contents($temporaryFile, $content) !== strlen($content)
            || !chmod($temporaryFile, 0755)
            || !rename($temporaryFile, $target)
        ) {
            throw new ComposerNotFoundException($this->labels->get('error.composerDownload.write', $target), 1798330004);
        }
    }

    private function fetch(string $url, int $timeout): string
    {
        try {
            $response = $this->requestFactory->request($url, 'GET', ['timeout' => $timeout]);
        } catch (\Throwable $e) {
            throw new ComposerNotFoundException($this->labels->get('error.composerDownload.failed', $url, $e->getMessage()), 1798330005, $e);
        }
        if ($response->getStatusCode() !== 200) {
            throw new ComposerNotFoundException($this->labels->get('error.composerDownload.failed', $url, 'HTTP ' . $response->getStatusCode()), 1798330006);
        }

        return (string)$response->getBody();
    }
}

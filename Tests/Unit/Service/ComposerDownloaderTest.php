<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use GuzzleHttp\Psr7\Response;
use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\ComposerDownloader;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\RecordingRequestFactory;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

#[RequiresPhpExtension('openssl')]
final class ComposerDownloaderTest extends UnitTestCase
{
    private const PHAR = '<?php echo "composer";';

    private string $target = '';
    private \OpenSSLAsymmetricKey $key;

    #[Before]
    protected function createKeyAndTarget(): void
    {
        $directory = Environment::getVarPath() . '/tests/' . uniqid('bin-');
        mkdir($directory, 0777, true);
        $this->testFilesToDelete[] = $directory;
        $this->target = $directory . '/composer.phar';
        $this->key = $this->createKey();
    }

    #[Test]
    public function signedReleaseForThisPhpVersionIsSaved(): void
    {
        self::assertSame($this->target, $this->download($this->sign(self::PHAR, $this->key)));
        self::assertSame(self::PHAR, file_get_contents($this->target));
        self::assertSame(0755, (int)fileperms($this->target) & 0777);
    }

    #[Test]
    public function fileWithASignatureOfAnotherKeyIsNotSaved(): void
    {
        $this->assertDownloadFails(1798330002, $this->sign(self::PHAR, $this->createKey()));
    }

    #[Test]
    public function changedFileIsNotSaved(): void
    {
        $this->assertDownloadFails(1798330002, $this->sign('something else', $this->key));
    }

    #[Test]
    public function fileWithoutSignatureIsNotSaved(): void
    {
        $this->assertDownloadFails(1798330002, '{}');
    }

    #[Test]
    public function releaseHasToSupportThePhpVersion(): void
    {
        $this->assertDownloadFails(1798330003, '', [['path' => '/download/9.0.0/composer.phar', 'min-php' => 990000]]);
    }

    #[Test]
    public function releaseCanNotPointToAnotherServer(): void
    {
        $this->assertDownloadFails(1798330003, '', [['path' => '@example.com/download/9/composer.phar', 'min-php' => 70205]]);
    }

    /**
     * @param list<array<string, mixed>> $releases
     */
    private function assertDownloadFails(int $code, string $signature, array $releases = []): void
    {
        try {
            $this->download($signature, $releases);
            self::fail('An exception was expected');
        } catch (ComposerNotFoundException $e) {
            self::assertSame($code, $e->getCode());
        }
        self::assertFileDoesNotExist($this->target);
    }

    /**
     * @param list<array<string, mixed>> $releases
     */
    private function download(string $signature, array $releases = []): string
    {
        $releases = $releases !== [] ? $releases : [
            ['path' => '/download/9.0.0/composer.phar', 'min-php' => 990000],
            ['path' => '/download/2.0.0/composer.phar', 'min-php' => 70205],
        ];
        $binaryProvider = self::createStub(ComposerBinaryProvider::class);
        $binaryProvider->method('getDownloadPath')->willReturn($this->target);

        return (new ComposerDownloader(
            new RecordingRequestFactory([
                'https://getcomposer.org/versions' => new Response(200, [], json_encode(['stable' => $releases], JSON_THROW_ON_ERROR)),
                'https://getcomposer.org/download/2.0.0/composer.phar' => new Response(200, [], self::PHAR),
                'https://getcomposer.org/download/2.0.0/composer.phar.sig' => new Response(200, [], $signature),
            ]),
            $binaryProvider,
            new EnglishLabels(),
            openssl_pkey_get_details($this->key)['key']
        ))->download();
    }

    private function createKey(): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);

        return $key;
    }

    private function sign(string $content, \OpenSSLAsymmetricKey $key): string
    {
        openssl_sign($content, $signature, $key, OPENSSL_ALGO_SHA384);

        return json_encode(['sha384' => base64_encode($signature)], JSON_THROW_ON_ERROR);
    }
}

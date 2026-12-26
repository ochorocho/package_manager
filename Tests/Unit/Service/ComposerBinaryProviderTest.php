<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Http\StreamFactory;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ComposerBinaryProviderTest extends UnitTestCase
{
    private const PHAR = '<?php echo "composer";';

    protected bool $backupEnvironment = true;
    private string|false $path = false;
    private string $projectPath = '';

    #[Before]
    protected function useEmptyProjectWithoutComposerInPath(): void
    {
        $this->path = getenv('PATH');
        putenv('PATH=/nonexistent');
        $this->projectPath = Environment::getVarPath() . '/tests/' . uniqid('project-');
        mkdir($this->projectPath, 0777, true);
        $this->testFilesToDelete[] = $this->projectPath;
        Environment::initialize(
            Environment::getContext(),
            true,
            true,
            $this->projectPath,
            $this->projectPath . '/public',
            Environment::getVarPath(),
            Environment::getConfigPath(),
            Environment::getCurrentScript(),
            'UNIX'
        );
    }

    #[After]
    protected function restorePath(): void
    {
        putenv('PATH=' . $this->path);
    }

    #[Test]
    public function verifiedDownloadIsUsed(): void
    {
        $subject = $this->createSubject(new Response(), hash('sha256', self::PHAR) . "  composer.phar\n");

        self::assertSame($this->projectPath . '/vendor/bin/composer.phar', $subject->getPath());
        self::assertSame(self::PHAR, file_get_contents($subject->getPath()));
    }

    #[Test]
    public function downloadIsRejectedWithoutChecksum(): void
    {
        self::assertFalse($this->createSubject(new Response(null, 503), '')->isAvailable());
        self::assertFileDoesNotExist($this->projectPath . '/vendor/bin/composer.phar');
    }

    #[Test]
    public function downloadIsRejectedWithWrongChecksum(): void
    {
        self::assertFalse($this->createSubject(new Response(), 'abc  composer.phar')->isAvailable());
        self::assertFileDoesNotExist($this->projectPath . '/vendor/bin/composer.phar');
    }

    private function createSubject(Response $checksumResponse, string $checksum): ComposerBinaryProvider
    {
        $streamFactory = new StreamFactory();
        $requestFactory = self::createStub(RequestFactory::class);
        $requestFactory->method('request')->willReturnCallback(
            static fn(string $url): Response => str_ends_with($url, '.sha256sum')
                ? $checksumResponse->withBody($streamFactory->createStream($checksum))
                : (new Response())->withBody($streamFactory->createStream(self::PHAR))
        );

        return new ComposerBinaryProvider($requestFactory);
    }
}

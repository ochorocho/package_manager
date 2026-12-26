<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Controller;

use Ochorocho\PackageManager\Cli\PhpBinaryProvider;
use Ochorocho\PackageManager\Controller\ComposerController;
use Ochorocho\PackageManager\Http\JsonResponder;
use Ochorocho\PackageManager\Search\PackageSearchService;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\ComposerDownloader;
use Ochorocho\PackageManager\Service\DiagnosisService;
use Ochorocho\PackageManager\Service\OperationLock;
use Ochorocho\PackageManager\Service\PackageProtectionService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ComposerControllerTest extends UnitTestCase
{
    #[Test]
    public function composerIsOnlyDownloadedAfterAConfirmation(): void
    {
        $composerDownloader = $this->createMock(ComposerDownloader::class);
        $composerDownloader->expects(self::once())->method('download')->willReturn('/project/vendor/bin/composer.phar');
        $subject = $this->createSubject($composerDownloader);

        self::assertSame(400, $subject->downloadComposer(new ServerRequest())->getStatusCode());
        self::assertSame(200, $subject->downloadComposer((new ServerRequest())->withParsedBody(['confirmed' => '1']))->getStatusCode());
    }

    private function createSubject(ComposerDownloader $composerDownloader): ComposerController
    {
        return new ComposerController(
            self::createStub(ComposerBinaryProvider::class),
            self::createStub(PhpBinaryProvider::class),
            $composerDownloader,
            self::createStub(DiagnosisService::class),
            new PackageProtectionService(self::createStub(ExtensionConfiguration::class)),
            self::createStub(PackageSearchService::class),
            new OperationLock(new LockFactory()),
            new JsonResponder(new EnglishLabels()),
            new EnglishLabels(),
        );
    }
}

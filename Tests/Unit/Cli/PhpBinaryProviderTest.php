<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Cli;

use Ochorocho\PackageManager\Cli\PhpBinaryProvider;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use Ochorocho\PhpCliDetector\BinaryValidationResult;
use Ochorocho\PhpCliDetector\DetectionResult;
use Ochorocho\PhpCliDetector\PhpCliDetector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use TYPO3\CMS\Core\Cache\Backend\TransientMemoryBackend;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PhpBinaryProviderTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;
    private PhpCliDetector&MockObject $detector;
    private VariableFrontend $cache;

    protected function setUp(): void
    {
        parent::setUp();
        $this->detector = $this->getMockBuilder(PhpCliDetector::class)
            ->onlyMethods(['detect', 'validateBinaryWithDetails', 'getFpmVersion'])
            ->getMock();
        $this->detector->method('getFpmVersion')->willReturn('8.3.10');
        $this->cache = new VariableFrontend('package_manager', new TransientMemoryBackend());
        $this->cache->getBackend()->setCache($this->cache);
    }

    #[Test]
    public function detectedMatchingBinaryIsUsed(): void
    {
        $this->detector->method('detect')->willReturn(new DetectionResult('8.3.10', '/usr/bin/php8.3', '8.3.9', false));

        $phpBinary = $this->createSubject()->get();

        self::assertSame('/usr/bin/php8.3', $phpBinary->path);
        self::assertFalse($phpBinary->isConfigured);
        self::assertNull($phpBinary->error);
    }

    #[Test]
    public function detectedBinaryWithOtherVersionIsNotUsed(): void
    {
        $this->detector->method('detect')->willReturn(new DetectionResult(
            '8.3.10',
            '/usr/bin/php',
            '8.1.0',
            true,
            [['path' => '/usr/bin/php', 'version' => '8.1.0']]
        ));

        $phpBinary = $this->createSubject()->get();

        self::assertFalse($phpBinary->isUsable());
        self::assertStringContainsString('/usr/bin/php (8.1.0)', (string)$phpBinary->error);
        self::assertStringContainsString('phpBinary', (string)$phpBinary->error);
    }

    #[Test]
    public function missingBinaryResultsInErrorPointingToTheSetting(): void
    {
        $this->detector->method('detect')->willReturn(new DetectionResult('8.3.10', null, null, true));

        $phpBinary = $this->createSubject()->get();

        self::assertFalse($phpBinary->isUsable());
        self::assertStringContainsString('phpBinary', (string)$phpBinary->error);
    }

    #[Test]
    public function matchingCgiBinaryIsUsedWithoutCliBinary(): void
    {
        $this->detector->method('detect')->willReturn(new DetectionResult('8.3.10', null, null, true, cgiBinary: '/usr/bin/php-cgi'));

        $phpBinary = $this->createSubject()->get();

        self::assertSame('/usr/bin/php-cgi', $phpBinary->path);
        self::assertTrue($phpBinary->isCgi);
    }

    #[Test]
    public function configuredBinaryOverridesDetection(): void
    {
        $this->detector->expects(self::never())->method('detect');
        $this->detector->method('validateBinaryWithDetails')->willReturn(BinaryValidationResult::success('8.3.1'));

        $phpBinary = $this->createSubject(' /opt/php83/bin/php ')->get();

        self::assertSame('/opt/php83/bin/php', $phpBinary->path);
        self::assertTrue($phpBinary->isConfigured);
        self::assertTrue($phpBinary->matchesWebVersion);
    }

    #[Test]
    public function configuredBinaryWithOtherVersionIsUsedButMarked(): void
    {
        $this->detector->method('validateBinaryWithDetails')->willReturn(BinaryValidationResult::success('8.4.1'));

        $phpBinary = $this->createSubject('/opt/php84/bin/php')->get();

        self::assertTrue($phpBinary->isUsable());
        self::assertFalse($phpBinary->matchesWebVersion);
    }

    #[Test]
    public function invalidConfiguredBinaryIsNotReplacedByDetection(): void
    {
        $this->detector->expects(self::never())->method('detect');
        $this->detector->method('validateBinaryWithDetails')->willReturn(BinaryValidationResult::notFound('/missing/php'));

        self::assertFalse($this->createSubject('/missing/php')->get()->isUsable());
    }

    #[Test]
    public function relativeConfiguredPathIsNotExecuted(): void
    {
        $this->detector->expects(self::never())->method('validateBinaryWithDetails');

        self::assertFalse($this->createSubject('php')->get()->isUsable());
    }

    #[Test]
    public function usableBinaryIsCachedAcrossRequests(): void
    {
        $this->detector->expects(self::once())->method('detect')
            ->willReturn(new DetectionResult('8.3.10', '/usr/bin/php8.3', '8.3.9', false));

        $this->createSubject()->get();

        self::assertSame('/usr/bin/php8.3', $this->createSubject()->get()->path);
    }

    #[Test]
    public function changedSettingIsNotServedFromCache(): void
    {
        $this->detector->method('detect')->willReturn(new DetectionResult('8.3.10', '/usr/bin/php8.3', '8.3.9', false));
        $this->detector->method('validateBinaryWithDetails')->willReturn(BinaryValidationResult::success('8.3.1'));
        $this->createSubject()->get();

        self::assertSame('/opt/php83/bin/php', $this->createSubject('/opt/php83/bin/php')->get()->path);
    }

    #[Test]
    public function errorsAreNotCached(): void
    {
        $this->detector->expects(self::exactly(2))->method('detect')
            ->willReturn(new DetectionResult('8.3.10', null, null, true));

        $this->createSubject()->get();
        $this->createSubject()->get();
    }

    private function createSubject(string $configuredPath = ''): PhpBinaryProvider
    {
        $extensionConfiguration = self::createStub(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')->willReturn(['phpBinary' => $configuredPath]);

        return new PhpBinaryProvider($this->detector, $extensionConfiguration, $this->cache, new EnglishLabels());
    }
}

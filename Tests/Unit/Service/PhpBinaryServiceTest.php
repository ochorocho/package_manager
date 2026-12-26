<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Exception\PhpBinaryException;
use Ochorocho\PackageManager\Service\PhpBinaryService;
use Ochorocho\PhpCliDetector\BinaryValidationResult;
use Ochorocho\PhpCliDetector\DetectionResult;
use Ochorocho\PhpCliDetector\PhpCliDetector;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\Backend\TransientMemoryBackend;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PhpBinaryServiceTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    #[Test]
    public function matchingCliBinaryIsUsed(): void
    {
        $service = $this->createService(new DetectionResult(PHP_VERSION, '/usr/bin/php', PHP_VERSION, false));

        $binary = $service->getBinary();

        self::assertSame('/usr/bin/php', $binary->path);
        self::assertFalse($binary->isCgi);
        self::assertTrue($binary->matchesWebVersion());
    }

    #[Test]
    public function versionMismatchWithoutCgiBinaryIsAnError(): void
    {
        $service = $this->createService(new DetectionResult(PHP_VERSION, '/usr/bin/php', '7.4.0', true));

        $this->expectException(PhpBinaryException::class);
        $this->expectExceptionMessage('"phpBinary" setting');
        $service->getBinary();
    }

    #[Test]
    public function noUsableBinaryIsAnError(): void
    {
        $service = $this->createService(new DetectionResult(PHP_VERSION, null, null, true));

        $this->expectException(PhpBinaryException::class);
        $service->getBinary();
    }

    #[Test]
    public function matchingCgiBinaryIsPreferredOverCliBinaryWithOtherVersion(): void
    {
        $service = $this->createService(
            new DetectionResult(PHP_VERSION, '/usr/bin/php', '7.4.0', true, [], null, '/usr/bin/php-cgi'),
            BinaryValidationResult::wrapperScript('/usr/bin/php-cgi', PHP_VERSION, 'cgi-fcgi')
        );

        $binary = $service->getBinary();

        self::assertSame('/usr/bin/php-cgi', $binary->path);
        self::assertTrue($binary->isCgi);
    }

    #[Test]
    public function settingOverridesDetection(): void
    {
        $service = $this->createService(null, BinaryValidationResult::success('7.4.0'), ' /opt/php/bin/php ');

        $binary = $service->getBinary();

        self::assertSame('/opt/php/bin/php', $binary->path);
        self::assertTrue($binary->isConfigured);
        self::assertFalse($binary->matchesWebVersion());
    }

    #[Test]
    public function invalidSettingIsAnErrorAndDoesNotFallBackToDetection(): void
    {
        $service = $this->createService(null, BinaryValidationResult::notFound('/missing'), '/missing');

        $this->expectException(PhpBinaryException::class);
        $this->expectExceptionMessage('/missing');
        $service->getBinary();
    }

    #[Test]
    public function detectionIsCachedUntilTheCacheIsCleared(): void
    {
        $detector = $this->createMock(PhpCliDetector::class);
        $detector->expects(self::exactly(2))->method('detect')
            ->willReturn(new DetectionResult(PHP_VERSION, PHP_BINARY, PHP_VERSION, false));
        $service = new PhpBinaryService($detector, $this->createConfiguration(''), $this->createCache());

        $service->getBinary();
        $service->getBinary();
        $service->clearCache();
        $service->getBinary();
    }

    #[Test]
    public function changedSettingIsNotAnsweredFromTheCache(): void
    {
        $cache = $this->createCache();
        $detector = self::createStub(PhpCliDetector::class);
        $detector->method('detect')->willReturn(new DetectionResult(PHP_VERSION, PHP_BINARY, PHP_VERSION, false));
        $detector->method('validateBinaryWithDetails')->willReturn(BinaryValidationResult::success(PHP_VERSION));

        (new PhpBinaryService($detector, $this->createConfiguration(''), $cache))->getBinary();
        $binary = (new PhpBinaryService($detector, $this->createConfiguration('/opt/php'), $cache))->getBinary();

        self::assertSame('/opt/php', $binary->path);
    }

    private function createService(
        ?DetectionResult $detected,
        ?BinaryValidationResult $validated = null,
        string $setting = ''
    ): PhpBinaryService {
        $detector = $this->createMock(PhpCliDetector::class);
        if ($detected === null) {
            $detector->expects(self::never())->method('detect');
        } else {
            $detector->method('detect')->willReturn($detected);
        }
        if ($validated !== null) {
            $detector->method('validateBinaryWithDetails')->willReturn($validated);
        }

        return new PhpBinaryService($detector, $this->createConfiguration($setting), $this->createCache());
    }

    private function createConfiguration(string $phpBinary): ExtensionConfiguration
    {
        $configuration = self::createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willReturn(['phpBinary' => $phpBinary]);

        return $configuration;
    }

    private function createCache(): VariableFrontend
    {
        $backend = new TransientMemoryBackend();
        $cache = new VariableFrontend('package_manager', $backend);
        $backend->setCache($cache);

        return $cache;
    }
}

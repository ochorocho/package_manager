<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Service\PackageProtectionService;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackageProtectionServiceTest extends UnitTestCase
{
    #[Test]
    public function configuredPackagesAreProtectedInAdditionToTheDefaults(): void
    {
        $configuration = self::createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willReturn(['protectedPackages' => 'b13/container, , vendor/site']);
        $service = new PackageProtectionService($configuration);

        self::assertTrue($service->isProtected('typo3/cms-core'));
        self::assertTrue($service->isProtected('ochorocho/package-manager'));
        self::assertTrue($service->isProtected('vendor/site'));
        self::assertFalse($service->isProtected('psr/log'));
        self::assertNotContains('', $service->getProtectedPackages());
    }

    #[Test]
    public function missingConfigurationKeepsTheDefaults(): void
    {
        $configuration = self::createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willThrowException(new \RuntimeException());

        self::assertTrue((new PackageProtectionService($configuration))->isProtected('typo3/cms-core'));
    }
}

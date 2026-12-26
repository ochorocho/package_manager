<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Service\PackageProtectionService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackageProtectionServiceTest extends UnitTestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function packages(): iterable
    {
        yield 'always protected' => ['typo3/cms-core', true];
        yield 'other case' => ['TYPO3/CMS-Core', true];
        yield 'from the setting' => ['vendor/site', true];
        yield 'from the setting, written in another case' => ['vendor/other', true];
        yield 'not protected' => ['georgringer/news', false];
    }

    #[Test]
    #[DataProvider('packages')]
    public function packageIsProtected(string $package, bool $expected): void
    {
        $configuration = self::createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willReturn(['protectedPackages' => ' vendor/site, Vendor/Other ,']);

        self::assertSame($expected, (new PackageProtectionService($configuration))->isProtected($package));
    }
}

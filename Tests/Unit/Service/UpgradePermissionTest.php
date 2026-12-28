<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Service\UpgradePermission;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\ApplicationContext;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class UpgradePermissionTest extends UnitTestCase
{
    protected bool $backupEnvironment = true;

    #[Test]
    #[TestWith(['Development', '0', true])]
    #[TestWith(['Development/Local', '0', true])]
    #[TestWith(['Production', '0', false])]
    #[TestWith(['Production/Staging', '1', true])]
    public function upgradeNeedsTheDevelopmentContextOrTheSetting(string $context, string $setting, bool $expected): void
    {
        Environment::initialize(
            new ApplicationContext($context),
            true,
            true,
            Environment::getProjectPath(),
            Environment::getPublicPath(),
            Environment::getVarPath(),
            Environment::getConfigPath(),
            Environment::getCurrentScript(),
            'UNIX'
        );
        $configuration = self::createStub(ExtensionConfiguration::class);
        $configuration->method('get')->willReturn($setting);

        self::assertSame($expected, (new UpgradePermission($configuration))->isGranted());
    }
}

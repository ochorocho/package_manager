<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Controller;

use Ochorocho\PackageManager\Controller\PackageController;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Http\JsonResponder;
use Ochorocho\PackageManager\Search\PackageSearchService;
use Ochorocho\PackageManager\Service\DependencyService;
use Ochorocho\PackageManager\Service\LicenseService;
use Ochorocho\PackageManager\Service\PackageDetailsService;
use Ochorocho\PackageManager\Service\PackageInformationService;
use Ochorocho\PackageManager\Service\PackageProtectionService;
use Ochorocho\PackageManager\Service\UpgradeReadinessService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackageControllerTest extends UnitTestCase
{
    #[Test]
    #[TestWith(['getPackageInfo'])]
    #[TestWith(['getPackageSuggestions'])]
    #[TestWith(['getDependents'])]
    #[TestWith(['getBlockers'])]
    public function readingEndpointsRejectInvalidPackageNames(string $action): void
    {
        $response = $this->createSubject(self::createStub(PackageInformationService::class))
            ->{$action}((new ServerRequest())->withQueryParams(['package' => '../../etc']));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function blockersNeedAValidVersion(): void
    {
        $response = $this->createSubject(self::createStub(PackageInformationService::class))
            ->getBlockers((new ServerRequest())->withQueryParams(['package' => 'a/b', 'version' => '--locked']));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function failedUpdateCheckIsAnError(): void
    {
        $packageInformation = self::createStub(PackageInformationService::class);
        $packageInformation->method('getOutdatedPackagesCached')
            ->willThrowException(new ComposerCommandFailedException('No network', 1798318005));

        self::assertSame(500, $this->createSubject($packageInformation)->getOutdatedPackages(new ServerRequest())->getStatusCode());
    }

    private function createSubject(PackageInformationService $packageInformation): PackageController
    {
        return new PackageController(
            $packageInformation,
            self::createStub(PackageDetailsService::class),
            self::createStub(PackageSearchService::class),
            new PackageProtectionService(self::createStub(ExtensionConfiguration::class)),
            self::createStub(DependencyService::class),
            self::createStub(LicenseService::class),
            self::createStub(UpgradeReadinessService::class),
            new JsonResponder(new EnglishLabels()),
            new EnglishLabels(),
        );
    }
}

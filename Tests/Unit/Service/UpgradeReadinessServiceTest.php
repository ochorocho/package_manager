<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Service\PackageDetailsService;
use Ochorocho\PackageManager\Service\PackageInformationService;
use Ochorocho\PackageManager\Service\UpgradePermission;
use Ochorocho\PackageManager\Service\UpgradeProgress;
use Ochorocho\PackageManager\Service\UpgradeReadinessService;
use Ochorocho\PackageManager\Service\UpgradeWizardList;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class UpgradeReadinessServiceTest extends UnitTestCase
{
    private const WIZARD = ['identifier' => 'wizard', 'title' => 'A wizard', 'description' => '', 'question' => null];

    /**
     * @return iterable<string, array{list<string>, string|null, bool}>
     */
    public static function availableVersions(): iterable
    {
        yield 'latest release of the next major version' => [['16.0.x-dev', 'v16.0.0', '15.4.x-dev', 'v15.4.9', 'v15.4.10', 'v14.3.14'], 'v15.4.10', true];
        yield 'only in development' => [['15.0.x-dev', '14.3.x-dev', 'v14.3.14'], '15.0.x-dev', false];
        yield 'none' => [['14.3.x-dev', 'v14.3.14'], null, false];
    }

    /**
     * @param list<string> $versions
     */
    #[Test]
    #[DataProvider('availableVersions')]
    public function nextMajorVersionIsChecked(array $versions, ?string $version, bool $isReleased): void
    {
        $result = $this->createSubject($versions)->check();

        self::assertSame([15, $version, $isReleased], [$result['major'], $result['version'], $result['isReleased']]);
    }

    #[Test]
    public function phpAndItsExtensionsAreChecked(): void
    {
        $result = $this->createSubject(requires: ['php' => '^99.0', 'ext-json' => '*', 'ext-nope' => '*', 'psr/log' => '^3'])->check();

        self::assertSame(['version' => PHP_VERSION, 'constraint' => '^99.0', 'isMet' => false], $result['php']);
        self::assertSame(['nope'], $result['missingExtensions']);
        self::assertTrue($this->createSubject(requires: ['php' => '^8.2'])->check()['php']['isMet']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, string>, string, string}>
     */
    public static function packages(): iterable
    {
        $old = ['typo3/cms-core' => '^14.0'];
        yield 'allowed' => [['requires' => ['typo3/cms-core' => '^13.4 || ^14 || ^15']], [], 'ready', ''];
        yield 'another system extension is limited' => [['requires' => ['typo3/cms-core' => '>=14', 'typo3/cms-backend' => '^14']], ['2.0.0' => '^14'], 'blocked', ''];
        yield 'latest suitable release' => [['requires' => $old], ['dev-main' => '^15', '3.1.0' => '^14 || ^15', '3.0.0' => '^15', '2.0.0' => '^14'], 'update', '3.1.0'];
        yield 'only a development version' => [['requires' => $old], ['dev-main' => '^15', '2.0.0' => '^14'], 'blocked', ''];
        yield 'local' => [['requires' => $old, 'isLocal' => true], ['3.0.0' => '^15'], 'local', ''];
        yield 'versions without requirements' => [['requires' => $old], ['3.0.0' => ''], 'unknown', ''];
        yield 'constraint that is not valid' => [['requires' => ['typo3/cms-core' => 'nonsense!']], [], 'unknown', ''];
    }

    /**
     * @param array<string, mixed> $package
     * @param array<string, string> $releases Version => TYPO3 constraint
     */
    #[Test]
    #[DataProvider('packages')]
    public function packagesAreChecked(array $package, array $releases, string $status, string $newVersion): void
    {
        $packages = $this->createSubject(package: $package, releases: $releases)->check()['packages'];

        self::assertCount(1, $packages);
        self::assertSame(['a/b', $status, $newVersion], [$packages[0]['name'], $packages[0]['status'], $packages[0]['newVersion']]);
    }

    #[Test]
    public function packagesThatDoNotNeedTypo3AreLeftOut(): void
    {
        // Named like a system extension, but with versions of its own
        self::assertSame([], $this->createSubject(package: ['requires' => ['typo3/cms-composer-installers' => '^5']])->check()['packages']);
    }

    #[Test]
    public function constraintThatPreventsTheVersionIsNamed(): void
    {
        $package = ['requires' => ['typo3/cms-core' => '>=14', 'typo3/cms-backend' => '^14.2']];

        self::assertSame('^14.2', $this->createSubject(package: $package)->check()['packages'][0]['constraint']);
    }

    #[Test]
    public function commandAndWizardsAreOnlyGivenIfThereIsANextVersion(): void
    {
        $package = ['requires' => ['typo3/cms-core' => '^14 || ^15']];
        $result = $this->createSubject(package: $package)->check();

        // "typo3/cms-setup" is not installed, as "typo3/cms-backend" replaces it.
        self::assertSame(['typo3/cms-core:^15.0', 'typo3/cms-setup:^15.0', 'a/b'], $result['upgrade']['packages']);
        self::assertSame([self::WIZARD], $result['wizards']);

        $result = $this->createSubject(['v14.3.14'], package: $package)->check();

        self::assertSame([[], []], [$result['upgrade']['packages'], $result['upgrade']['commands']]);
        self::assertSame([], $result['wizards']);
    }

    /**
     * @param array<string, mixed> $package
     */
    #[Test]
    #[TestWith([['isLocal' => true]])]
    #[TestWith([['version' => 'dev-main']])]
    public function packagesWithoutAStableReleaseAreNotNamedIfTheyFit(array $package): void
    {
        $result = $this->createSubject(package: $package + ['requires' => ['typo3/cms-core' => '^14 || ^15']])->check();

        self::assertSame(['typo3/cms-core:^15.0', 'typo3/cms-setup:^15.0'], $result['upgrade']['packages']);
    }

    /**
     * @param list<string> $versions
     * @param array<string, string> $requires
     * @param array<string, mixed> $package
     * @param array<string, string> $releases
     */
    private function createSubject(array $versions = ['v15.0.0'], array $requires = [], array $package = [], array $releases = []): UpgradeReadinessService
    {
        $defaults = ['version' => 'v14.3.14', 'type' => 'typo3-cms-framework', 'requires' => [], 'replaces' => [], 'isLocal' => false];
        $packageInformation = self::createStub(PackageInformationService::class);
        $packageInformation->method('getAvailablePackage')->willReturn(['versions' => $versions, 'requires' => $requires]);
        $packageInformation->method('getInstalledPackages')->willReturn([
            'typo3/cms-core' => $defaults,
            'typo3/cms-backend' => ['requires' => ['typo3/cms-core' => '14.3.14'], 'replaces' => ['typo3/cms-setup']] + $defaults,
            'typo3/cms-composer-installers' => ['type' => 'composer-plugin'] + $defaults,
            'a/b' => $package + ['type' => 'typo3-cms-extension'] + $defaults,
        ]);
        $packageDetails = self::createStub(PackageDetailsService::class);
        $packageDetails->method('getVersions')->willReturn(array_map(
            static fn(string $version, string $typo3): array => ['version' => $version, 'time' => '', 'php' => '', 'typo3' => $typo3],
            array_keys($releases),
            $releases
        ));
        $packageInformation->method('getRequirements')->willReturn(['require' => ['typo3/cms-core', 'typo3/cms-setup', 'a/b'], 'require-dev' => []]);
        $upgradeWizards = self::createStub(UpgradeWizardList::class);
        $upgradeWizards->method('getOpenWizards')->willReturn([self::WIZARD]);
        $typo3Version = self::createStub(Typo3Version::class);
        $typo3Version->method('getMajorVersion')->willReturn(14);

        return new UpgradeReadinessService($packageInformation, $packageDetails, $upgradeWizards, $typo3Version, self::createStub(UpgradePermission::class), self::createStub(UpgradeProgress::class));
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Exception\SearchFailedException;
use Ochorocho\PackageManager\Service\PackageDetailsService;
use Ochorocho\PackageManager\Service\PackageInformationService;
use Ochorocho\PackageManager\Service\PackagistService;
use Ochorocho\PackageManager\Service\RepositoryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackageDetailsServiceTest extends UnitTestCase
{
    #[Test]
    #[TestWith([false, true])]
    #[TestWith([true, false])]
    public function nameIsNotSentToPackagist(bool $isPublic, bool $isPackagistEnabled): void
    {
        $packagistService = $this->createMock(PackagistService::class);
        $packagistService->expects(self::never())->method(self::anything());
        $packageInformation = $this->createPackageInformation($isPublic);
        $packageInformation->method('getAvailablePackage')->willReturn(['versions' => ['1.1.0', '1.0.0'], 'suggests' => ['c/d' => 'why']]);
        $subject = $this->createSubject($packageInformation, $packagistService, $isPackagistEnabled);

        self::assertSame(['1.1.0', '1.0.0'], array_column($subject->getVersions('a/b'), 'version'));
        self::assertSame(['c/d' => 'why'], $subject->getSuggestions('a/b', $isPublic));
    }

    #[Test]
    public function publicPackageIsReadFromPackagist(): void
    {
        $versions = ['1.0.0' => ['version' => '1.0.0', 'time' => '', 'php' => '', 'typo3' => '']];
        $packagistService = self::createStub(PackagistService::class);
        $packagistService->method('getPackageVersions')->willReturn($versions);

        self::assertSame($versions, $this->createSubject($this->createPackageInformation(true), $packagistService, true)->getVersions('a/b'));
    }

    #[Test]
    public function unreachablePackagistIsNoFailure(): void
    {
        $packagistService = self::createStub(PackagistService::class);
        $packagistService->method('getPackageVersions')->willThrowException(new SearchFailedException('No network', 1));

        self::assertSame([], $this->createSubject($this->createPackageInformation(true), $packagistService, true)->getVersions('a/b'));
    }

    #[Test]
    public function unreachableRepositoryIsNoFailure(): void
    {
        $packageInformation = $this->createPackageInformation(false);
        $packageInformation->method('getAvailablePackage')->willThrowException(new ComposerCommandFailedException('No network', 1));

        self::assertSame([], $this->createSubject($packageInformation, self::createStub(PackagistService::class), true)->getVersions('a/b'));
    }

    /**
     * @return iterable<string, array{string, array<string, array{string, array<string, string>}>, array<string, bool|null>}>
     */
    public static function compatibleVersions(): iterable
    {
        yield 'TYPO3 and PHP' => ['a/b', [
            '5.0.0' => ['^8.2', ['typo3/cms-core' => '^15']],
            '4.0.0' => ['^99', ['typo3/cms-core' => '^14']],
            '3.0.0' => ['^8.2', ['typo3/cms-core' => '^13.4 || ^14.3']],
            '2.0.0' => ['', []],
        ], ['3.0.0' => true, '2.0.0' => true]];
        yield 'another system extension' => ['a/b', [
            '3.0.0' => ['', ['typo3/cms-core' => '^14', 'typo3/cms-form' => '^13']],
        ], []];
        yield 'package of the namespace that is no system extension' => ['a/b', [
            '3.0.0' => ['', ['typo3/cms-composer-installers' => '^5']],
        ], ['3.0.0' => true]];
        yield 'invalid requirement' => ['a/b', ['3.0.0' => ['', ['typo3/cms-core' => 'not a version']]], []];
        yield 'installed version is always shown' => ['a/b', [
            '1.0.0' => ['', ['typo3/cms-core' => '^12']],
        ], ['1.0.0' => false]];
        yield 'limit applies to the compatible versions' => ['a/b', [
            ...array_fill_keys(array_map(static fn(int $i): string => '9.0.' . $i, range(1, 30)), ['', ['typo3/cms-core' => '^15']]),
            '3.0.0' => ['', []],
        ], ['3.0.0' => true]];
        yield 'TYPO3 itself' => ['typo3/cms-form', [
            'v15.0.0' => ['', ['typo3/cms-core' => '15.0.0']],
            'v14.3.15' => ['', ['typo3/cms-core' => '14.3.15']],
        ], ['v14.3.15' => true]];
    }

    /**
     * @param array<string, array{string, array<string, string>}> $versions
     * @param array<string, bool|null> $expected
     */
    #[Test]
    #[DataProvider('compatibleVersions')]
    public function onlyCompatibleVersionsAreOffered(string $packageName, array $versions, array $expected): void
    {
        $packagistVersions = [];
        foreach ($versions as $version => [$php, $extensions]) {
            $packagistVersions[$version] = ['version' => $version, 'time' => '', 'php' => $php, 'typo3' => $extensions['typo3/cms-core'] ?? '', 'extensions' => $extensions];
        }
        $packagistService = self::createStub(PackagistService::class);
        $packagistService->method('getPackageVersions')->willReturn($packagistVersions);

        self::assertSame(
            $expected,
            array_column($this->createSubject($this->createPackageInformation(true), $packagistService, true)->getCompatibleVersions($packageName), 'isCompatible', 'version')
        );
    }

    #[Test]
    public function versionsOfOtherRepositoriesAreNotChecked(): void
    {
        $packageInformation = $this->createPackageInformation(false);
        $packageInformation->method('getAvailablePackage')->willReturn(['versions' => ['1.1.0', '1.0.0']]);

        self::assertSame(
            [null, null],
            array_column($this->createSubject($packageInformation, self::createStub(PackagistService::class), true)->getCompatibleVersions('a/b'), 'isCompatible')
        );
    }

    private function createPackageInformation(bool $isPublic): PackageInformationService&\PHPUnit\Framework\MockObject\Stub
    {
        $packageInformation = self::createStub(PackageInformationService::class);
        $packageInformation->method('getInstalledPackages')->willReturn([
            'a/b' => ['name' => 'a/b', 'version' => '1.0.0', 'isFromPackagist' => $isPublic],
            'typo3/cms-core' => ['name' => 'typo3/cms-core', 'version' => 'v14.3.14', 'type' => 'typo3-cms-framework', 'isFromPackagist' => $isPublic],
            'typo3/cms-form' => ['name' => 'typo3/cms-form', 'version' => 'v14.3.14', 'type' => 'typo3-cms-framework', 'isFromPackagist' => $isPublic],
        ]);

        return $packageInformation;
    }

    private function createSubject(PackageInformationService $packageInformation, PackagistService $packagistService, bool $isPackagistEnabled): PackageDetailsService
    {
        $repositoryService = self::createStub(RepositoryService::class);
        $repositoryService->method('isPackagistEnabled')->willReturn($isPackagistEnabled);

        $typo3Version = self::createStub(Typo3Version::class);
        $typo3Version->method('getVersion')->willReturn('14.3.14');
        $typo3Version->method('getMajorVersion')->willReturn(14);

        return new PackageDetailsService($packageInformation, $packagistService, $repositoryService, $typo3Version, new NullLogger());
    }
}

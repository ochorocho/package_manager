<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\PackageDetailsService;
use Ochorocho\PackageManager\Service\PackagistService;
use Ochorocho\PackageManager\Service\RepositoryService;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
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
        $composerService = $this->createComposerService($isPublic);
        $composerService->method('getAvailablePackage')->willReturn(['versions' => ['1.1.0', '1.0.0'], 'suggests' => ['c/d' => 'why']]);
        $subject = $this->createSubject($composerService, $packagistService, $isPackagistEnabled);

        self::assertSame(['1.1.0', '1.0.0'], array_column($subject->getVersions('a/b'), 'version'));
        self::assertSame(['c/d' => 'why'], $subject->getSuggestions('a/b', $isPublic));
    }

    #[Test]
    public function publicPackageIsReadFromPackagist(): void
    {
        $versions = ['1.0.0' => ['version' => '1.0.0', 'time' => '', 'php' => '', 'typo3' => '']];
        $packagistService = self::createStub(PackagistService::class);
        $packagistService->method('getPackageVersions')->willReturn($versions);

        self::assertSame($versions, $this->createSubject($this->createComposerService(true), $packagistService, true)->getVersions('a/b'));
    }

    #[Test]
    public function unreachableRepositoryIsNoFailure(): void
    {
        $composerService = $this->createComposerService(false);
        $composerService->method('getAvailablePackage')->willThrowException(new ComposerCommandFailedException('No network', 1));

        self::assertSame([], $this->createSubject($composerService, self::createStub(PackagistService::class), true)->getVersions('a/b'));
    }

    private function createComposerService(bool $isPublic): ComposerService&\PHPUnit\Framework\MockObject\Stub
    {
        $composerService = self::createStub(ComposerService::class);
        $composerService->method('getInstalledPackages')->willReturn(['a/b' => ['name' => 'a/b', 'isFromPackagist' => $isPublic]]);

        return $composerService;
    }

    private function createSubject(ComposerService $composerService, PackagistService $packagistService, bool $isPackagistEnabled): PackageDetailsService
    {
        $repositoryService = self::createStub(RepositoryService::class);
        $repositoryService->method('isPackagistEnabled')->willReturn($isPackagistEnabled);

        return new PackageDetailsService($composerService, $packagistService, $repositoryService, new NullLogger());
    }
}

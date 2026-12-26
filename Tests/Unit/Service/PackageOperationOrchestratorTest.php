<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\PackageOperationOrchestrator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackageOperationOrchestratorTest extends UnitTestCase
{
    #[Test]
    public function dryRunChangesNothingElse(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->method('requirePackages')->willReturn($this->createResult(true));
        $composerService->expects(self::never())->method('runExtensionSetup');
        $composerService->expects(self::never())->method('flushCache');

        $this->createSubject($composerService)->execute('require', ['a/b'], true);
    }

    #[Test]
    public function removalFlushesCachesWithoutExtensionSetup(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->method('removePackages')->willReturn($this->createResult(true));
        $composerService->expects(self::never())->method('runExtensionSetup');
        $composerService->expects(self::once())->method('flushCache')->willReturn($this->createResult(true));

        self::assertTrue($this->createSubject($composerService)->execute('remove', ['a/b'], false)->ranCacheFlush());
    }

    #[Test]
    public function failedExtensionSetupKeepsThePackagesAndFlushesCaches(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->method('requirePackages')->willReturn($this->createResult(true));
        $composerService->method('runExtensionSetup')->willReturn($this->createResult(false));
        $composerService->expects(self::once())->method('flushCache')->willReturn($this->createResult(true));
        $composerService->expects(self::never())->method('removePackages');

        $result = $this->createSubject($composerService)->execute('require', ['a/b'], false);

        self::assertTrue($result->composer->success);
        self::assertFalse($result->extensionSetupSucceeded());
    }

    #[Test]
    public function failedComposerCommandSkipsTheFollowingSteps(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->method('updatePackages')->willReturn($this->createResult(false));
        $composerService->expects(self::never())->method('runExtensionSetup');
        $composerService->expects(self::never())->method('flushCache');

        $this->createSubject($composerService)->execute('update', ['a/b'], false);
    }

    #[Test]
    public function restoredPackagesAreSetUp(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->method('installFromLock')->willReturn($this->createResult(true));
        $composerService->expects(self::once())->method('runExtensionSetup')->willReturn($this->createResult(true));
        $composerService->expects(self::once())->method('flushCache')->willReturn($this->createResult(true));

        $this->createSubject($composerService)->execute('install', [], false);
    }

    #[Test]
    #[TestWith(['  - Upgrading a/b (1.0 => 1.1)', true, 1])]
    #[TestWith(['  - Removing a/b (1.0)', true, 1])]
    #[TestWith(['  - Installing a/b (1.0)', true, 0])]
    #[TestWith(['  - Upgrading a/b (1.0 => 1.1)', false, 0])]
    public function localChangesAreCheckedBeforeFilesAreReplaced(string $output, bool $dryRun, int $expectedChecks): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->method('updatePackages')->willReturn(new ComposerResult(true, '', $output, 0, $dryRun));
        $composerService->method('runExtensionSetup')->willReturn($this->createResult(true));
        $composerService->method('flushCache')->willReturn($this->createResult(true));
        $composerService->expects(self::exactly($expectedChecks))->method('getLocalChanges')->willReturn([]);

        $this->createSubject($composerService)->execute('update', [], $dryRun);
    }

    #[Test]
    public function clearingTheComposerCacheKeepsTheTypo3Caches(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->expects(self::once())->method('clearComposerCache')->willReturn($this->createResult(true));
        $composerService->expects(self::never())->method('flushCache');

        self::assertTrue($this->createSubject($composerService)->execute('clear-cache', [], false)->composer->success);
    }

    private function createSubject(ComposerService $composerService): PackageOperationOrchestrator
    {
        return new PackageOperationOrchestrator($composerService, self::createStub(FrontendInterface::class));
    }

    private function createResult(bool $success): ComposerResult
    {
        return new ComposerResult($success, '', '', $success ? 0 : 1, false);
    }
}

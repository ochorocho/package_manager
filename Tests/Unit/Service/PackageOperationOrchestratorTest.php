<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\PackageOperationOrchestrator;
use Ochorocho\PackageManager\Service\UpgradeProgress;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Information\Typo3Version;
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

    #[Test]
    public function upgradeStoresEachStepBeforeItStarts(): void
    {
        $events = [];
        $log = static function (string $event) use (&$events): void {
            $events[] = $event;
        };
        $composerService = $this->createComposerService($log);

        $result = $this->createSubject($composerService, $this->createProgress($log))->execute('upgrade', ['typo3/cms-core:^15.0'], false);

        self::assertTrue($result->composer->success);
        self::assertSame(['copies', 'composer', 'step cache', 'cache:flush', 'step setup', 'extension:setup', 'step done'], $events);
    }

    #[Test]
    public function failedUpgradeRestoresTheFilesOfComposer(): void
    {
        $events = [];
        $log = static function (string $event) use (&$events): void {
            $events[] = $event;
        };

        $result = $this->createSubject($this->createComposerService($log, failing: 'composer'), $this->createProgress($log))
            ->execute('upgrade', ['typo3/cms-core:^15.0'], false);

        self::assertFalse($result->composer->success);
        self::assertSame(['copies', 'composer', 'restored', 'failed'], $events);
    }

    /**
     * @param list<string> $steps
     */
    #[Test]
    #[TestWith(['cache:flush', ['step cache', 'cache:flush']])]
    #[TestWith(['extension:setup', ['step cache', 'cache:flush', 'step setup', 'extension:setup']])]
    public function upgradeStopsAtTheStepThatFails(string $failing, array $steps): void
    {
        $events = [];
        $log = static function (string $event) use (&$events): void {
            $events[] = $event;
        };

        $result = $this->createSubject($this->createComposerService($log, $failing), $this->createProgress($log))
            ->execute('upgrade', ['typo3/cms-core:^15.0'], false);

        self::assertTrue($result->composer->success);
        // The packages stay, only the failed step has to be repeated.
        self::assertSame(['copies', 'composer', ...$steps, 'failed'], $events);
    }

    #[Test]
    public function continuedUpgradeDoesNotRunComposerAgain(): void
    {
        $events = [];
        $log = static function (string $event) use (&$events): void {
            $events[] = $event;
        };

        $this->createSubject($this->createComposerService($log), $this->createProgress($log))->execute('upgrade-continue', [], false);

        self::assertSame(['step cache', 'cache:flush', 'step setup', 'extension:setup', 'step done'], $events);
    }

    #[Test]
    public function previewOfAnUpgradeChangesNothing(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->expects(self::once())->method('upgradePackages')->with(['a/b'], true)->willReturn($this->createResult(true));
        $composerService->expects(self::never())->method('runExtensionSetup');
        $progress = $this->createMock(UpgradeProgress::class);
        $progress->expects(self::never())->method('start');

        $this->createSubject($composerService, $progress)->execute('upgrade', ['a/b'], true);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function wizardRunsWithTheAnswerOfTheUser(bool $deny): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->expects(self::once())->method('runUpgradeWizard')->with('wizard', $deny)->willReturn($this->createResult(true));
        $composerService->expects(self::never())->method('flushCache');

        $this->createSubject($composerService)->execute('upgrade-wizard', ['wizard'], false, new OperationOptions(denyWizard: $deny));
    }

    /**
     * @param callable(string): void $log
     */
    private function createComposerService(callable $log, string $failing = ''): ComposerService
    {
        $composerService = self::createStub(ComposerService::class);
        foreach (['upgradePackages' => 'composer', 'flushCache' => 'cache:flush', 'runExtensionSetup' => 'extension:setup'] as $method => $event) {
            $composerService->method($method)->willReturnCallback(function () use ($log, $event, $failing): ComposerResult {
                $log($event);
                return $this->createResult($event !== $failing);
            });
        }
        return $composerService;
    }

    /**
     * @param callable(string): void $log
     */
    private function createProgress(callable $log): UpgradeProgress
    {
        $progress = self::createStub(UpgradeProgress::class);
        $progress->method('start')->willReturnCallback(static fn() => $log('copies'));
        $progress->method('restoreFiles')->willReturnCallback(static fn() => $log('restored'));
        $progress->method('fail')->willReturnCallback(static fn() => $log('failed'));
        $progress->method('setStep')->willReturnCallback(static fn(string $step) => $log('step ' . $step));
        return $progress;
    }

    private function createSubject(ComposerService $composerService, ?UpgradeProgress $progress = null): PackageOperationOrchestrator
    {
        return new PackageOperationOrchestrator(
            $composerService,
            self::createStub(FrontendInterface::class),
            $progress ?? self::createStub(UpgradeProgress::class),
            new Typo3Version()
        );
    }

    private function createResult(bool $success): ComposerResult
    {
        return new ComposerResult($success, '', '', $success ? 0 : 1, false);
    }
}

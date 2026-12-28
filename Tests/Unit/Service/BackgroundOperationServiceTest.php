<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\Operation;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Dto\OperationState;
use Ochorocho\PackageManager\Exception\OperationInProgressException;
use Ochorocho\PackageManager\Service\BackgroundOperationService;
use Ochorocho\PackageManager\Service\ComposerRunner;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\OperationLock;
use Ochorocho\PackageManager\Service\OperationResult;
use Ochorocho\PackageManager\Service\OperationStore;
use Ochorocho\PackageManager\Service\PackageOperationOrchestrator;
use Ochorocho\PackageManager\Service\UpgradeProgress;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class BackgroundOperationServiceTest extends UnitTestCase
{
    protected bool $backupEnvironment = true;

    private OperationStore $store;
    private OperationLock $lock;

    protected function setUp(): void
    {
        parent::setUp();
        // Keeps away from an operation of the real installation.
        $varPath = Environment::getVarPath() . '/tests/operation-' . bin2hex(random_bytes(4));
        mkdir($varPath, 0777, true);
        $this->testFilesToDelete[] = $varPath;
        Environment::initialize(
            Environment::getContext(),
            true,
            true,
            Environment::getProjectPath(),
            Environment::getPublicPath(),
            $varPath,
            Environment::getConfigPath(),
            Environment::getCurrentScript(),
            'UNIX'
        );
        $this->store = new OperationStore();
        $this->lock = new OperationLock(new LockFactory());
    }

    #[Test]
    public function operationIsStartedThenRunAndKeepsItsResult(): void
    {
        $composer = $this->createMock(ComposerRunner::class);
        $composer->expects(self::once())->method('startTypo3')->willReturn(null);
        $composerService = $this->createMock(ComposerService::class);
        $composerService->expects(self::once())->method('updatePackages')
            ->with(['a/b'], true, new OperationOptions(patchOnly: true))
            ->willReturn(new ComposerResult(true, 'done', '', 0, true));
        $subject = $this->createSubject($composerService, $composer);

        $id = $subject->start('update', ['a/b'], true, new OperationOptions(patchOnly: true), 1)->id;
        self::assertSame(OperationState::Starting, $subject->getCurrent()?->state);

        self::assertTrue($subject->run($id));
        self::assertSame(OperationState::Finished, $subject->getCurrent()->state);
        self::assertSame('done', $subject->getCurrent()->result?->composer->output);
    }

    #[Test]
    public function operationRunsOnlyOnceAndOnlyWithItsId(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->expects(self::once())->method('removePackages')->willReturn(new ComposerResult(true, '', '', 0, true));
        $subject = $this->createSubject($composerService);
        $id = $subject->start('remove', ['a/b'], true, new OperationOptions(), 1)->id;

        self::assertFalse($subject->run('other'));
        self::assertTrue($subject->run($id));
        self::assertFalse($subject->run($id));
    }

    #[Test]
    public function secondOperationIsRejectedWhileTheFirstOneStarts(): void
    {
        $subject = $this->createSubject(self::createStub(ComposerService::class));
        $subject->start('remove', ['a/b'], true, new OperationOptions(), 1);

        $this->expectException(OperationInProgressException::class);

        $subject->start('remove', ['c/d'], true, new OperationOptions(), 2);
    }

    #[Test]
    public function runningOperationKeepsItsStateWhileTheLockIsHeld(): void
    {
        $this->store->save($this->createOperation(OperationState::Running));
        $subject = $this->createSubject(self::createStub(ComposerService::class));

        $state = $this->lock->run(static fn(): ?OperationState => $subject->getCurrent()?->state);

        self::assertSame(OperationState::Running, $state);
    }

    #[Test]
    public function operationWithoutProcessIsAborted(): void
    {
        $this->store->save($this->createOperation(OperationState::Running));
        file_put_contents($this->store->createLogFile(), 'PHP Fatal error');

        $operation = $this->createSubject(self::createStub(ComposerService::class))->getCurrent();

        self::assertSame(OperationState::Aborted, $operation?->state);
        self::assertStringContainsString('stopped before it was finished', (string)$operation->result?->composer->errorOutput);
        self::assertStringContainsString('PHP Fatal error', (string)$operation->result?->composer->errorOutput);
    }

    #[Test]
    public function processThatNeverStartsIsAborted(): void
    {
        $this->store->save($this->createOperation(OperationState::Starting, time() - 120));
        $subject = $this->createSubject(self::createStub(ComposerService::class));

        self::assertSame(OperationState::Aborted, $subject->getCurrent()?->state);
        self::assertFalse($subject->run('id'), 'A late process must not run an operation that was reported as aborted');
    }

    #[Test]
    public function failedStartIsReportedAtOnce(): void
    {
        $composer = self::createStub(ComposerRunner::class);
        $composer->method('startTypo3')->willReturn('No PHP');

        $operation = $this->createSubject(self::createStub(ComposerService::class), $composer)->start('remove', ['a/b'], true, new OperationOptions(), 1);

        self::assertSame(OperationState::Aborted, $operation->state);
        self::assertSame('No PHP', $operation->result?->composer->errorOutput);
    }

    #[Test]
    public function resultIsKeptForADay(): void
    {
        $subject = $this->createSubject(self::createStub(ComposerService::class));

        $this->store->save($this->createOperation(OperationState::Finished, time() - 80000));
        self::assertNotNull($subject->getCurrent());

        $this->store->save($this->createOperation(OperationState::Finished, time() - 90000));
        self::assertNull($subject->getCurrent());
    }

    #[Test]
    public function unreadableFileIsNoOperation(): void
    {
        $this->store->save($this->createOperation(OperationState::Finished));
        file_put_contents(Environment::getVarPath() . '/package_manager/operation', 'O:8:"stdClass":0:{}');

        self::assertNull($this->store->load());
    }

    /**
     * @param list<string> $packages
     */
    #[Test]
    #[TestWith([true, 'preview', 'update', ['a/b'], true, 1, true])]
    #[TestWith([false, 'other', 'update', ['a/b'], true, 1, true])]
    #[TestWith([false, 'preview', 'remove', ['a/b'], true, 1, true])]
    #[TestWith([false, 'preview', 'update', ['a/b', 'c/d'], true, 1, true])]
    #[TestWith([false, 'preview', 'update', ['a/b'], false, 1, true])]
    #[TestWith([false, 'preview', 'update', ['a/b'], true, 2, true])]
    #[TestWith([false, 'preview', 'update', ['a/b'], true, 1, false])]
    public function onlyTheSameCommandOfTheSameUserIsPreviewed(bool $expected, string $id, string $kind, array $packages, bool $patchOnly, int $userId, bool $success): void
    {
        $options = new OperationOptions(patchOnly: true);
        $result = new OperationResult('update', ['a/b'], new ComposerResult($success, '', '', 0, true), null, null, '');
        $this->store->save(new Operation('preview', 'update', ['a/b'], true, $options, 1, time(), OperationState::Finished, $result));

        $isPreviewed = $this->createSubject(self::createStub(ComposerService::class))
            ->isPreviewed($id, $kind, $packages, new OperationOptions(patchOnly: $patchOnly), $userId);

        self::assertSame($expected, $isPreviewed);
    }

    private function createOperation(OperationState $state, ?int $createdAt = null): Operation
    {
        return new Operation('id', 'remove', ['a/b'], false, new OperationOptions(), 1, $createdAt ?? time(), $state);
    }

    private function createSubject(ComposerService $composerService, ?ComposerRunner $composer = null): BackgroundOperationService
    {
        return new BackgroundOperationService(
            $this->store,
            $this->lock,
            new PackageOperationOrchestrator(
                $composerService,
                self::createStub(FrontendInterface::class),
                self::createStub(UpgradeProgress::class),
                new Typo3Version()
            ),
            $composer ?? self::createStub(ComposerRunner::class),
            new EnglishLabels()
        );
    }
}

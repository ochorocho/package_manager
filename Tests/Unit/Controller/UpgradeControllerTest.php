<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Controller;

use Ochorocho\PackageManager\Controller\UpgradeController;
use Ochorocho\PackageManager\Dto\Operation;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Dto\OperationState;
use Ochorocho\PackageManager\Http\JsonResponder;
use Ochorocho\PackageManager\Http\OperationResponder;
use Ochorocho\PackageManager\Service\BackgroundOperationService;
use Ochorocho\PackageManager\Service\UpgradePermission;
use Ochorocho\PackageManager\Service\UpgradeProgress;
use Ochorocho\PackageManager\Service\UpgradeReadinessService;
use Ochorocho\PackageManager\Service\UpgradeWizardList;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class UpgradeControllerTest extends UnitTestCase
{
    private const PACKAGES = ['typo3/cms-core:^15.0', 'a/b'];

    private OperationResponder&MockObject $operations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operations = $this->createMock(OperationResponder::class);
    }

    #[Test]
    public function upgradeNeedsThePermission(): void
    {
        $this->operations->expects(self::never())->method('start');
        $this->operations->expects(self::never())->method('startPreviewed');

        self::assertSame(403, $this->upgrade(['dryRun' => '1'], isAllowed: false)->getStatusCode());
        self::assertSame(403, $this->upgrade(['dryRun' => '0', 'previewId' => 'id', 'hasBackup' => '1'], isAllowed: false)->getStatusCode());
    }

    #[Test]
    public function previewUsesThePackagesOfTheReadinessCheck(): void
    {
        $this->operations->expects(self::once())->method('start')
            ->with('upgrade', self::PACKAGES, true)->willReturn(new JsonResponse([]));

        $this->upgrade(['dryRun' => '1', 'packages' => ['evil/package']]);
    }

    #[Test]
    public function upgradeNeedsABackup(): void
    {
        $this->operations->expects(self::never())->method('startPreviewed');

        self::assertSame(400, $this->upgrade(['dryRun' => '0', 'previewId' => 'id'])->getStatusCode());
    }

    #[Test]
    public function interruptedUpgradeIsNeitherRepeatedNorClosed(): void
    {
        $this->operations->expects(self::never())->method('start');
        $this->operations->expects(self::never())->method('startPreviewed');
        $progress = $this->createMock(UpgradeProgress::class);
        $progress->method('isInterrupted')->willReturn(true);
        $progress->expects(self::never())->method('clear');
        $subject = $this->createSubject(progress: $progress);

        self::assertSame(409, $subject->upgrade((new ServerRequest())->withParsedBody(['dryRun' => '1']))->getStatusCode());
        self::assertSame(409, $subject->upgrade((new ServerRequest())->withParsedBody(['dryRun' => '0', 'previewId' => 'id', 'hasBackup' => '1']))->getStatusCode());
        self::assertSame(409, $subject->finish(new ServerRequest())->getStatusCode());
    }

    #[Test]
    public function upgradeUsesThePackagesOfThePreview(): void
    {
        $this->operations->expects(self::once())->method('startPreviewed')
            ->with('id', 'upgrade', self::PACKAGES)->willReturn(new JsonResponse([]));

        $this->upgrade(['dryRun' => '0', 'previewId' => 'id', 'hasBackup' => '1', 'packages' => ['evil/package']]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string|null, int}>
     */
    public static function rejectedSteps(): iterable
    {
        yield 'other operation' => [['kind' => 'remove', 'confirmed' => '1'], 'done', 400];
        yield 'not confirmed' => [['kind' => 'reference-index'], 'done', 400];
        yield 'unknown wizard' => [['kind' => 'upgrade-wizard', 'confirmed' => '1', 'packages' => ['other']], 'done', 404];
        yield 'nothing to continue' => [['kind' => 'upgrade-continue', 'confirmed' => '1'], null, 409];
        yield 'Composer was not finished' => [['kind' => 'upgrade-continue', 'confirmed' => '1'], 'composer', 409];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[Test]
    #[DataProvider('rejectedSteps')]
    public function stepIsRejected(array $body, ?string $step, int $status): void
    {
        $this->operations->expects(self::never())->method('start');

        self::assertSame($status, $this->createSubject(step: $step)->runStep((new ServerRequest())->withParsedBody($body))->getStatusCode());
    }

    #[Test]
    public function wizardIsStartedWithTheAnswerOfTheUser(): void
    {
        $this->operations->expects(self::once())->method('start')
            ->with('upgrade-wizard', ['wizard'], false, new OperationOptions(denyWizard: true))->willReturn(new JsonResponse([]));

        $this->createSubject()->runStep((new ServerRequest())->withParsedBody(
            ['kind' => 'upgrade-wizard', 'confirmed' => '1', 'packages' => ['wizard'], 'denyWizard' => '1']
        ));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function upgrade(array $body, bool $isAllowed = true): ResponseInterface
    {
        return $this->createSubject($isAllowed)->upgrade((new ServerRequest())->withParsedBody($body));
    }

    private function createSubject(bool $isAllowed = true, ?string $step = 'done', ?UpgradeProgress $progress = null): UpgradeController
    {
        $operationService = self::createStub(BackgroundOperationService::class);
        $operationService->method('getCurrent')->willReturn(
            new Operation('id', 'upgrade', self::PACKAGES, true, new OperationOptions(), 1, time(), OperationState::Finished)
        );
        $readiness = self::createStub(UpgradeReadinessService::class);
        $readiness->method('check')->willReturn(['upgrade' => ['packages' => self::PACKAGES]]);
        $permission = self::createStub(UpgradePermission::class);
        $permission->method('isGranted')->willReturn($isAllowed);
        if ($progress === null) {
            $progress = self::createStub(UpgradeProgress::class);
            $progress->method('load')->willReturn($step === null ? null : ['from' => '14.3.14', 'step' => $step, 'isFailed' => false]);
        }
        $wizards = self::createStub(UpgradeWizardList::class);
        $wizards->method('has')->willReturnCallback(static fn(string $identifier): bool => $identifier === 'wizard');

        return new UpgradeController(
            $this->operations,
            $operationService,
            $readiness,
            $permission,
            $progress,
            $wizards,
            new Typo3Version(),
            self::createStub(UriBuilder::class),
            new JsonResponder(new EnglishLabels()),
            new EnglishLabels(),
        );
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Controller;

use Ochorocho\PackageManager\Cli\PhpBinaryProvider;
use Ochorocho\PackageManager\Controller\PackageManagerAjaxController;
use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\Operation;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Dto\OperationState;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Exception\OperationInProgressException;
use Ochorocho\PackageManager\Search\PackageSearchService;
use Ochorocho\PackageManager\Service\BackgroundOperationService;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\ComposerDownloader;
use Ochorocho\PackageManager\Service\ComposerOutputParser;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\DependencyService;
use Ochorocho\PackageManager\Service\DiagnosisService;
use Ochorocho\PackageManager\Service\LicenseService;
use Ochorocho\PackageManager\Service\OperationLock;
use Ochorocho\PackageManager\Service\OperationResult;
use Ochorocho\PackageManager\Service\PackageDetailsService;
use Ochorocho\PackageManager\Service\PackageProtectionService;
use Ochorocho\PackageManager\Service\RepositoryService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackageManagerAjaxControllerTest extends UnitTestCase
{
    #[Test]
    public function operationIsStartedInTheBackground(): void
    {
        $operationService = $this->createMock(BackgroundOperationService::class);
        $operationService->expects(self::once())->method('start')
            ->with('require', ['a/b', 'c/d'], true)
            ->willReturn($this->createOperation(OperationState::Starting));

        $response = $this->createSubject(operationService: $operationService)
            ->requirePackage((new ServerRequest())->withParsedBody(['packages' => ['a/b', 'c/d'], 'dryRun' => 'true']));

        self::assertSame(202, $response->getStatusCode());
        self::assertFalse($this->decode($response)['operation']['isDone']);
        self::assertNull($this->decode($response)['operation']['result']);
    }

    #[Test]
    public function finishedOperationContainsTheParsedResult(): void
    {
        $operationService = self::createStub(BackgroundOperationService::class);
        $operationService->method('getCurrent')->willReturn($this->createOperation(
            OperationState::Finished,
            new ComposerResult(true, '', '  - Installing a/b (1.0.0)', 0, true)
        ));

        $operation = $this->decode($this->createSubject(operationService: $operationService)->getOperation(new ServerRequest()))['operation'];

        self::assertTrue($operation['isDone']);
        self::assertSame('a/b', $operation['result']['parsed']['operations'][0]['package']);
    }

    #[Test]
    public function onlyLocalChangesOfAffectedPackagesAreReported(): void
    {
        $composer = new ComposerResult(true, '', '  - Upgrading a/b (1.0 => 1.1)', 0, true);
        $operation = $this->createOperation(OperationState::Finished)->with(
            OperationState::Finished,
            new OperationResult('update', [], $composer, null, null, '', ['a/b' => ['./A.php'], 'c/d' => ['./C.php']])
        );
        $operationService = self::createStub(BackgroundOperationService::class);
        $operationService->method('getCurrent')->willReturn($operation);

        $response = $this->createSubject(operationService: $operationService)->getOperation(new ServerRequest());

        self::assertSame(['a/b' => ['./A.php']], $this->decode($response)['operation']['result']['localChanges']);
    }

    #[Test]
    public function abortedOperationNamesTheReason(): void
    {
        $operationService = self::createStub(BackgroundOperationService::class);
        $operationService->method('getCurrent')->willReturn($this->createOperation(
            OperationState::Aborted,
            new ComposerResult(false, '', "The reason\nPHP Fatal error", 1, true)
        ));

        $operation = $this->decode($this->createSubject(operationService: $operationService)->getOperation(new ServerRequest()))['operation'];

        self::assertSame(['The reason'], $operation['result']['parsed']['errors']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, int}>
     */
    public static function rejectedOperations(): iterable
    {
        yield 'no package' => ['requirePackage', [], 400];
        yield 'option instead of a package' => ['requirePackage', ['packages' => ['a/b', '--working-dir=/tmp']], 400];
        yield 'update with wildcard' => ['updatePackage', ['packages' => ['typo3/*']], 400];
        yield 'update to a version' => ['updatePackage', ['packages' => ['a/b:2.0']], 400];
        yield 'option instead of a version' => ['requirePackage', ['packages' => ['a/b:--working-dir=/tmp']], 400];
        yield 'empty version' => ['requirePackage', ['packages' => ['a/b:']], 400];
        yield 'installation of all packages' => ['requirePackage', ['all' => 'true'], 400];
        yield 'removal of all packages' => ['removePackage', ['all' => 'true'], 400];
        yield 'removal with wildcard' => ['removePackage', ['packages' => ['typo3/cms-*']], 400];
        yield 'removal of a protected package' => ['removePackage', ['packages' => ['typo3/cms-core']], 403];
        yield 'removal of a protected package in other case' => ['removePackage', ['packages' => ['a/b', 'TYPO3/cms-core']], 403];
        yield 'missing confirmation' => ['removePackage', ['packages' => ['a/b'], 'dryRun' => 'false'], 400];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[Test]
    #[DataProvider('rejectedOperations')]
    public function invalidOperationNeverReachesComposer(string $action, array $body, int $expectedStatus): void
    {
        $operationService = $this->createMock(BackgroundOperationService::class);
        $operationService->expects(self::never())->method('start');

        $response = $this->createSubject(operationService: $operationService)->{$action}((new ServerRequest())->withParsedBody($body));

        self::assertSame($expectedStatus, $response->getStatusCode());
        self::assertSame('error', $this->decode($response)['status']);
    }

    #[Test]
    #[TestWith(['getPackageInfo'])]
    #[TestWith(['getPackageSuggestions'])]
    #[TestWith(['getDependents'])]
    #[TestWith(['getBlockers'])]
    public function readingEndpointsRejectInvalidPackageNames(string $action): void
    {
        $response = $this->createSubject(self::createStub(ComposerService::class))
            ->{$action}((new ServerRequest())->withQueryParams(['package' => '../../etc']));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function versionIsPassedOn(): void
    {
        $operationService = $this->createMock(BackgroundOperationService::class);
        $operationService->expects(self::once())->method('start')
            ->with('require', ['a/b:^2.0 || ^3.0'], true)
            ->willReturn($this->createOperation(OperationState::Starting));

        $this->createSubject(operationService: $operationService)
            ->requirePackage((new ServerRequest())->withParsedBody(['packages' => ['a/b:^2.0 || ^3.0']]));
    }

    #[Test]
    public function allPackagesAreUpdatedWithOptions(): void
    {
        $operationService = $this->createMock(BackgroundOperationService::class);
        $operationService->expects(self::once())->method('start')
            ->with('update', [], true, new OperationOptions(patchOnly: true))
            ->willReturn($this->createOperation(OperationState::Starting));

        $this->createSubject(operationService: $operationService)
            ->updatePackage((new ServerRequest())->withParsedBody(['all' => 'true', 'patchOnly' => 'true']));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int}>
     */
    public static function rejectedMaintenance(): iterable
    {
        yield 'unknown command' => [['kind' => 'global', 'confirmed' => '1', 'dryRun' => '0'], 400];
        yield 'update of a Composer the module did not download' => [['kind' => 'self-update', 'confirmed' => '1'], 400];
        yield 'rebuild without confirmation' => [['kind' => 'dump-autoload'], 400];
        yield 'reinstall with a dry run, which Composer does not have' => [['kind' => 'reinstall', 'packages' => ['a/b'], 'dryRun' => '1'], 400];
        yield 'reinstall without package' => [['kind' => 'reinstall', 'confirmed' => '1'], 400];
        yield 'reinstall with option' => [['kind' => 'reinstall', 'packages' => ['--working-dir=/'], 'confirmed' => '1'], 400];
        yield 'reinstall of a missing package' => [['kind' => 'reinstall', 'packages' => ['c/d'], 'confirmed' => '1'], 404];
        yield 'restore without confirmation' => [['kind' => 'install', 'dryRun' => '0'], 400];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[Test]
    #[DataProvider('rejectedMaintenance')]
    public function invalidMaintenanceIsRejected(array $body, int $status): void
    {
        $composerService = self::createStub(ComposerService::class);
        $composerService->method('getInstalledPackages')->willReturn(['a/b' => ['name' => 'a/b']]);
        $operationService = $this->createMock(BackgroundOperationService::class);
        $operationService->expects(self::never())->method('start');

        $response = $this->createSubject($composerService, $operationService)->maintain((new ServerRequest())->withParsedBody($body));

        self::assertSame($status, $response->getStatusCode());
    }

    #[Test]
    #[TestWith([['kind' => 'install'], 'install', [], true])]
    #[TestWith([['kind' => 'install', 'dryRun' => '0', 'confirmed' => '1'], 'install', [], false])]
    #[TestWith([['kind' => 'bump'], 'bump', [], true])]
    #[TestWith([['kind' => 'reinstall', 'packages' => ['a/b'], 'confirmed' => '1'], 'reinstall', ['a/b'], false])]
    #[TestWith([['kind' => 'clear-cache', 'confirmed' => '1'], 'clear-cache', [], false])]
    public function maintenanceIsStarted(array $body, string $kind, array $packages, bool $dryRun): void
    {
        $composerService = self::createStub(ComposerService::class);
        $composerService->method('getInstalledPackages')->willReturn(['a/b' => ['name' => 'a/b']]);
        $operationService = $this->createMock(BackgroundOperationService::class);
        $operationService->expects(self::once())->method('start')
            ->with($kind, $packages, $dryRun)
            ->willReturn($this->createOperation(OperationState::Starting));

        $response = $this->createSubject($composerService, $operationService)->maintain((new ServerRequest())->withParsedBody($body));

        self::assertSame(202, $response->getStatusCode());
    }

    #[Test]
    public function blockersNeedAValidVersion(): void
    {
        $response = $this->createSubject(self::createStub(ComposerService::class))
            ->getBlockers((new ServerRequest())->withQueryParams(['package' => 'a/b', 'version' => '--locked']));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    #[TestWith(['addRepository', ['name' => 'not valid', 'type' => 'vcs', 'url' => 'https://example.com/a']])]
    #[TestWith(['addRepository', ['name' => 'a', 'type' => 'package', 'url' => 'https://example.com/a']])]
    #[TestWith(['addRepository', ['name' => 'a', 'type' => 'vcs', 'url' => 'ext::sh -c id']])]
    #[TestWith(['addRepository', ['name' => 'a', 'type' => 'path', 'url' => '../../']])]
    #[TestWith(['setAuth', ['type' => 'bearer', 'host' => 'https://example.com', 'credentials' => ['token' => 'secret']]])]
    public function invalidConfigurationIsRejectedBeforeAnythingIsChanged(string $action, array $body): void
    {
        $repositoryService = $this->createMock(RepositoryService::class);
        $repositoryService->expects(self::never())->method(self::anything());

        $response = $this->createSubject(repositoryService: $repositoryService)->{$action}((new ServerRequest())->withParsedBody($body));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function composerIsOnlyDownloadedAfterAConfirmation(): void
    {
        $composerDownloader = $this->createMock(ComposerDownloader::class);
        $composerDownloader->expects(self::once())->method('download')->willReturn('/project/vendor/bin/composer.phar');
        $subject = $this->createSubject(composerDownloader: $composerDownloader);

        self::assertSame(400, $subject->downloadComposer(new ServerRequest())->getStatusCode());
        self::assertSame(200, $subject->downloadComposer((new ServerRequest())->withParsedBody(['confirmed' => '1']))->getStatusCode());
    }

    #[Test]
    public function runningOperationIsReportedAsConflict(): void
    {
        $operationService = self::createStub(BackgroundOperationService::class);
        $operationService->method('start')->willThrowException(new OperationInProgressException('Still running', 1798318004));

        $response = $this->createSubject(operationService: $operationService)
            ->updatePackage((new ServerRequest())->withParsedBody(['packages' => ['a/b']]));

        self::assertSame(409, $response->getStatusCode());
        self::assertStringStartsWith('Another package operation', $this->decode($response)['message']);
    }

    #[Test]
    public function failedUpdateCheckIsAnError(): void
    {
        $composerService = self::createStub(ComposerService::class);
        $composerService->method('getOutdatedPackagesCached')
            ->willThrowException(new ComposerCommandFailedException('No network', 1798318005));

        self::assertSame(500, $this->createSubject($composerService)->getOutdatedPackages(new ServerRequest())->getStatusCode());
    }

    private function createSubject(?ComposerService $composerService = null, ?BackgroundOperationService $operationService = null, ?RepositoryService $repositoryService = null, ?ComposerDownloader $composerDownloader = null): PackageManagerAjaxController
    {
        $composerService ??= self::createStub(ComposerService::class);

        return new PackageManagerAjaxController(
            $composerService,
            self::createStub(PackageDetailsService::class),
            new PackageProtectionService(self::createStub(ExtensionConfiguration::class)),
            $repositoryService ?? self::createStub(RepositoryService::class),
            self::createStub(PackageSearchService::class),
            $operationService ?? self::createStub(BackgroundOperationService::class),
            self::createStub(PhpBinaryProvider::class),
            self::createStub(ComposerBinaryProvider::class),
            $composerDownloader ?? self::createStub(ComposerDownloader::class),
            new ComposerOutputParser(new EnglishLabels()),
            new OperationLock(new LockFactory()),
            new EnglishLabels(),
            self::createStub(DependencyService::class),
            self::createStub(DiagnosisService::class),
            self::createStub(LicenseService::class),
            new Context(),
        );
    }

    private function createOperation(OperationState $state, ?ComposerResult $result = null): Operation
    {
        return new Operation(
            'id',
            'require',
            ['a/b'],
            true,
            new OperationOptions(),
            1,
            0,
            $state,
            $result === null ? null : new OperationResult('require', ['a/b'], $result, null, null, $result->output)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response): array
    {
        return json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }
}

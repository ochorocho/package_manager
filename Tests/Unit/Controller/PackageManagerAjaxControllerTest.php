<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Controller;

use Ochorocho\PackageManager\Cli\PhpBinaryProvider;
use Ochorocho\PackageManager\Controller\PackageManagerAjaxController;
use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\UpdateOptions;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Exception\OperationInProgressException;
use Ochorocho\PackageManager\Search\PackageSearchService;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\ComposerOutputParser;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\DependencyService;
use Ochorocho\PackageManager\Service\OperationLock;
use Ochorocho\PackageManager\Service\PackageOperationOrchestrator;
use Ochorocho\PackageManager\Service\PackageProtectionService;
use Ochorocho\PackageManager\Service\PackagistService;
use Ochorocho\PackageManager\Service\RepositoryService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackageManagerAjaxControllerTest extends UnitTestCase
{
    #[Test]
    public function packageIsInstalledTogetherWithSuggestedPackages(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->expects(self::once())->method('requirePackages')
            ->with(['a/b', 'c/d'], true)
            ->willReturn(new ComposerResult(true, '', '  - Installing a/b (1.0.0)', 0, true));

        $response = $this->createSubject($composerService)
            ->requirePackage((new ServerRequest())->withParsedBody(['packages' => ['a/b', 'c/d'], 'dryRun' => 'true']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('a/b', $this->decode($response)['parsed']['operations'][0]['package']);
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
        $composerService = $this->createMock(ComposerService::class);
        $composerService->expects(self::never())->method('requirePackages');
        $composerService->expects(self::never())->method('updatePackages');
        $composerService->expects(self::never())->method('removePackages');

        $response = $this->createSubject($composerService)->{$action}((new ServerRequest())->withParsedBody($body));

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
    public function versionIsPassedToComposer(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->expects(self::once())->method('requirePackages')
            ->with(['a/b:^2.0 || ^3.0'], true)
            ->willReturn(new ComposerResult(true, '', '', 0, true));

        $this->createSubject($composerService)
            ->requirePackage((new ServerRequest())->withParsedBody(['packages' => ['a/b:^2.0 || ^3.0']]));
    }

    #[Test]
    public function allPackagesAreUpdatedWithOptions(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->expects(self::once())->method('updatePackages')
            ->with([], true, new UpdateOptions(patchOnly: true))
            ->willReturn(new ComposerResult(true, '', '', 0, true));

        $response = $this->createSubject($composerService)
            ->updatePackage((new ServerRequest())->withParsedBody(['all' => 'true', 'patchOnly' => 'true']));

        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function blockersNeedAValidVersion(): void
    {
        $response = $this->createSubject(self::createStub(ComposerService::class))
            ->getBlockers((new ServerRequest())->withQueryParams(['package' => 'a/b', 'version' => '--locked']));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function runningOperationIsReportedAsConflict(): void
    {
        $lock = self::createStub(OperationLock::class);
        $lock->method('run')->willThrowException(new OperationInProgressException('Still running', 1798318004));

        $response = $this->createSubject(self::createStub(ComposerService::class), $lock)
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

    private function createSubject(ComposerService $composerService, ?OperationLock $lock = null): PackageManagerAjaxController
    {
        return new PackageManagerAjaxController(
            $composerService,
            self::createStub(PackagistService::class),
            new PackageProtectionService(self::createStub(ExtensionConfiguration::class)),
            self::createStub(RepositoryService::class),
            self::createStub(PackageSearchService::class),
            new PackageOperationOrchestrator($composerService, self::createStub(FrontendInterface::class)),
            self::createStub(PhpBinaryProvider::class),
            self::createStub(ComposerBinaryProvider::class),
            new ComposerOutputParser(new EnglishLabels()),
            $lock ?? new OperationLock(new LockFactory()),
            new EnglishLabels(),
            self::createStub(DependencyService::class),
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

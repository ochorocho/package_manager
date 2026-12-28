<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Controller;

use Ochorocho\PackageManager\Controller\RepositoryController;
use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\RepositoryProblem;
use Ochorocho\PackageManager\Http\JsonResponder;
use Ochorocho\PackageManager\Service\CredentialCheck;
use Ochorocho\PackageManager\Service\OperationLock;
use Ochorocho\PackageManager\Service\RemoteRepositoryCheck;
use Ochorocho\PackageManager\Service\RepositoryDirectoryCheck;
use Ochorocho\PackageManager\Service\RepositoryService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class RepositoryControllerTest extends UnitTestCase
{
    private ?RemoteRepositoryCheck $remoteCheck = null;

    #[Test]
    #[TestWith(['addRepository', ['name' => 'not valid', 'type' => 'vcs', 'url' => 'https://example.com/a']])]
    #[TestWith(['addRepository', ['name' => 'a', 'type' => 'package', 'url' => 'https://example.com/a']])]
    #[TestWith(['addRepository', ['name' => 'a', 'type' => 'vcs', 'url' => 'ext::sh -c id']])]
    #[TestWith(['addRepository', ['name' => 'a', 'type' => 'path', 'url' => '../../']])]
    #[TestWith(['addRepository', ['name' => 'a', 'type' => 'path', 'url' => 'missing/*']])]
    #[TestWith(['addRepository', ['name' => 'a', 'type' => 'artifact', 'url' => 'missing']])]
    #[TestWith(['setAuth', ['type' => 'bearer', 'host' => 'https://example.com', 'credentials' => ['token' => 'secret']]])]
    #[TestWith(['checkAuth', ['type' => 'unknown', 'host' => 'example.com']])]
    #[TestWith(['checkAuth', ['type' => 'bearer', 'host' => 'example.com/path']])]
    public function invalidConfigurationIsRejectedBeforeAnythingIsChanged(string $action, array $body): void
    {
        $repositoryService = $this->createMock(RepositoryService::class);
        $repositoryService->expects(self::never())->method(self::anything());

        $response = $this->createSubject($repositoryService)->{$action}((new ServerRequest())->withParsedBody($body));

        self::assertSame(400, $response->getStatusCode());
    }

    /**
     * The form is built from the types, values of auth.json never leave the server.
     */
    #[Test]
    public function repositoriesAreListedWithTheTypesOfCredentials(): void
    {
        $repositoryService = self::createStub(RepositoryService::class);
        $repositoryService->method('listAuth')->willReturn([['host' => 'example.com', 'type' => 'bearer']]);

        $data = json_decode((string)$this->createSubject($repositoryService)->getRepositories(new ServerRequest())->getBody(), true);

        self::assertSame([['host' => 'example.com', 'type' => 'bearer']], $data['auth']);
        self::assertContains('gitlab-token', array_column($data['authTypes'], 'value'));
    }

    #[Test]
    #[TestWith([true, 'ok'])]
    #[TestWith([false, 'error'])]
    public function resultOfAChangeIsReported(bool $success, string $status): void
    {
        $repositoryService = $this->createMock(RepositoryService::class);
        $repositoryService->expects(self::once())->method('setAuth')
            ->with('bearer', 'example.com', ['token' => 'secret'])
            ->willReturn(new ComposerResult($success, '', 'Reason', $success ? 0 : 1, false));

        $body = (string)$this->createSubject($repositoryService)
            ->setAuth((new ServerRequest())->withParsedBody(['type' => 'bearer', 'host' => 'example.com', 'credentials' => ['token' => 'secret']]))
            ->getBody();

        self::assertSame([$status, 'Reason'], [json_decode($body, true)['status'], json_decode($body, true)['errorOutput']]);
        self::assertStringNotContainsString('secret', $body);
    }

    #[Test]
    #[TestWith([[], 422, 0])]
    #[TestWith([['force' => '1'], 200, 1])]
    public function unconfirmedRepositoryIsOnlyAddedOnRequest(array $body, int $status, int $calls): void
    {
        $this->remoteCheck = self::createStub(RemoteRepositoryCheck::class);
        $this->remoteCheck->method('findProblem')->willReturn(RepositoryProblem::LoginRequired);
        $repositoryService = $this->createMock(RepositoryService::class);
        $repositoryService->expects(self::exactly($calls))->method('addRepository')->willReturn(new ComposerResult(true, '', '', 0, false));

        $response = $this->createSubject($repositoryService)
            ->addRepository((new ServerRequest())->withParsedBody(['name' => 'a', 'type' => 'vcs', 'url' => 'https://example.com/a'] + $body));

        self::assertSame($status, $response->getStatusCode());
    }

    private function createSubject(RepositoryService $repositoryService): RepositoryController
    {
        return new RepositoryController(
            $repositoryService,
            new RepositoryDirectoryCheck(new EnglishLabels()),
            $this->remoteCheck ?? self::createStub(RemoteRepositoryCheck::class),
            self::createStub(CredentialCheck::class),
            new OperationLock(new LockFactory()),
            new JsonResponder(new EnglishLabels()),
            new EnglishLabels(),
        );
    }
}

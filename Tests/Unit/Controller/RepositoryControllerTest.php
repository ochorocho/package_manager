<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Controller;

use Ochorocho\PackageManager\Controller\RepositoryController;
use Ochorocho\PackageManager\Http\JsonResponder;
use Ochorocho\PackageManager\Service\OperationLock;
use Ochorocho\PackageManager\Service\RepositoryService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class RepositoryControllerTest extends UnitTestCase
{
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

        $response = $this->createSubject($repositoryService)->{$action}((new ServerRequest())->withParsedBody($body));

        self::assertSame(400, $response->getStatusCode());
    }

    private function createSubject(RepositoryService $repositoryService): RepositoryController
    {
        return new RepositoryController(
            $repositoryService,
            new OperationLock(new LockFactory()),
            new JsonResponder(new EnglishLabels()),
            new EnglishLabels(),
        );
    }
}

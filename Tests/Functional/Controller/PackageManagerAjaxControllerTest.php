<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Functional\Controller;

use Ochorocho\PackageManager\Controller\PackageManagerAjaxController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class PackageManagerAjaxControllerTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['ochorocho/package-manager'];
    protected bool $initializeDatabase = false;

    /**
     * @return \Generator<string, array{string}>
     */
    public static function actionsWithPackageNames(): \Generator
    {
        yield 'require' => ['requirePackage'];
        yield 'update' => ['updatePackage'];
        yield 'remove' => ['removePackage'];
        yield 'info' => ['getPackageInfo'];
        yield 'suggestions' => ['getPackageSuggestions'];
    }

    #[Test]
    #[DataProvider('actionsWithPackageNames')]
    public function optionsAreNotAcceptedAsPackageName(string $action): void
    {
        $response = $this->call($action, ['package' => '--working-dir=/tmp', 'packages' => ['b13/container', '--working-dir=/tmp']]);

        self::assertSame(400, $response['code']);
        self::assertStringContainsString('Invalid package name', $response['body']['message']);
    }

    #[Test]
    public function changeNeedsAConfirmation(): void
    {
        $response = $this->call('requirePackage', ['packages' => ['b13/container'], 'dryRun' => 'false']);

        self::assertSame(400, $response['code']);
        self::assertStringContainsString('Confirmation required', $response['body']['message']);
    }

    #[Test]
    public function protectedPackageCantBeRemovedTogetherWithOthers(): void
    {
        $response = $this->call('removePackage', ['packages' => ['b13/container', 'typo3/cms-core']]);

        self::assertSame(403, $response['code']);
        self::assertStringContainsString('typo3/cms-core', $response['body']['message']);
    }

    #[Test]
    public function resultOfAnUnknownOperationIsUnknown(): void
    {
        self::assertSame(400, $this->call('getOperationResult', ['operationId' => '../x'])['code']);
        self::assertSame('unknown', $this->call('getOperationResult', ['operationId' => str_repeat('a', 32)])['body']['state']);
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array{code: int, body: array<string, mixed>}
     */
    private function call(string $action, array $parameters): array
    {
        $request = (new ServerRequest('https://example.com/', 'POST'))->withQueryParams($parameters)->withParsedBody($parameters);
        $response = $this->get(PackageManagerAjaxController::class)->{$action}($request);

        return ['code' => $response->getStatusCode(), 'body' => json_decode((string)$response->getBody(), true)];
    }
}

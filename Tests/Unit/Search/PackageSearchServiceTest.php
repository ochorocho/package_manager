<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Search;

use GuzzleHttp\Psr7\Response;
use Ochorocho\PackageManager\Dto\PackageInfo;
use Ochorocho\PackageManager\Exception\SearchFailedException;
use Ochorocho\PackageManager\Http\RepositoryClient;
use Ochorocho\PackageManager\Search\PackageSearchService;
use Ochorocho\PackageManager\Service\PackagistService;
use Ochorocho\PackageManager\Service\RepositoryService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\RecordingRequestFactory;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackageSearchServiceTest extends UnitTestCase
{
    #[Test]
    public function otherResultsAreKeptIfARepositoryFails(): void
    {
        $packagistService = self::createStub(PackagistService::class);
        $packagistService->method('search')->willReturn([
            'packages' => [PackageInfo::named('a/news', 'packagist.org')], 'total' => 1, 'page' => 1, 'perPage' => 15, 'totalPages' => 1,
        ]);

        $result = $this->createSubject($packagistService)->search('news');

        self::assertSame([['label' => 'broken', 'httpStatus' => 401]], $result['failures']);
        self::assertSame('vendor/news', $result['localResults'][0]->name);
        self::assertSame(1, $result['packagistResults']['total']);
        self::assertSame(['works', 'Packagist.org'], array_column($result['sources'], 'label'));
    }

    #[Test]
    public function localResultsAreKeptIfPackagistFails(): void
    {
        $packagistService = self::createStub(PackagistService::class);
        $packagistService->method('search')->willThrowException(new SearchFailedException('No network', 1));

        $result = $this->createSubject($packagistService)->search('news', 2);

        self::assertSame(['label' => 'Packagist.org', 'httpStatus' => null], $result['failures'][1]);
        self::assertCount(1, $result['localResults']);
        self::assertSame([0, 2], [$result['packagistResults']['total'], $result['packagistResults']['page']]);
    }

    private function createSubject(PackagistService $packagistService): PackageSearchService
    {
        $repositoryService = self::createStub(RepositoryService::class);
        $repositoryService->method('listRepositories')->willReturn([
            ['name' => '0', 'label' => 'broken', 'type' => 'composer', 'url' => 'https://broken.example.com'],
            ['name' => '1', 'label' => 'works', 'type' => 'composer', 'url' => 'https://works.example.com'],
        ]);
        $cache = self::createStub(FrontendInterface::class);
        $cache->method('get')->willReturn(false);
        $requestFactory = new RecordingRequestFactory([
            'https://broken.example.com/packages.json' => new Response(401),
            'https://works.example.com/packages.json' => new Response(200, [], '{"packages":{"vendor/news":{"1.0.0":{"version":"1.0.0"}}}}'),
        ]);

        return new PackageSearchService($packagistService, $repositoryService, new RepositoryClient($requestFactory, $repositoryService), $cache, new NullLogger());
    }
}

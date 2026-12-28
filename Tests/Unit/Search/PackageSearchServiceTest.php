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
use PHPUnit\Framework\Attributes\DataProvider;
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
            'packages' => [PackageInfo::named('a/news', 'packagist.org')], 'total' => 1, 'page' => 1, 'perPage' => 15, 'totalPages' => 1, 'isLimited' => false,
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

    #[Test]
    public function allResultsAreMergedWithThoseOfOtherRepositories(): void
    {
        $packagistService = self::createStub(PackagistService::class);
        $packagistService->method('searchAll')->willReturn([
            'packages' => [PackageInfo::named('vendor/news', 'packagist.org'), PackageInfo::named('a/news', 'packagist.org')],
            'total' => 2, 'page' => 1, 'perPage' => 15, 'totalPages' => 1, 'isLimited' => false,
        ]);

        $result = $this->createSubject($packagistService)->search('news', all: true);

        self::assertSame(['vendor/news'], array_column($result['localResults'], 'name'));
        self::assertSame(['a/news'], array_column($result['packagistResults']['packages'], 'name'));
        self::assertSame(['works' => 1, 'Packagist.org' => 1], array_column($result['sources'], 'count', 'label'));
    }

    /**
     * Repositories have the packages vendor/news and vendor/other, Packagist finds
     * vendor/news and, by a keyword, vendor/other.
     *
     * @return \Generator<string, array{list<array<string, mixed>>, array<string, list<string>>, array<string, int>}>
     */
    public static function repositoriesAndSources(): \Generator
    {
        $first = ['label' => 'first', 'url' => 'https://first.example.com'];
        $second = ['label' => 'second', 'url' => 'https://second.example.com'];
        $packagist = ['label' => 'mirror', 'url' => 'https://repo.packagist.org'];

        yield 'only Packagist' => [
            [], ['vendor/news' => ['packagist.org'], 'vendor/other' => ['packagist.org']], ['Packagist.org' => 2],
        ];
        yield 'the first repository wins, also for packages found by a keyword' => [
            [$first, $second], ['vendor/news' => ['first'], 'vendor/other' => ['first']], ['first' => 2],
        ];
        yield 'following repositories are considered if one is not canonical' => [
            [['canonical' => false] + $first, $second],
            ['vendor/news' => ['first', 'second'], 'vendor/other' => ['first', 'second']],
            ['first' => 2],
        ];
        yield 'excluded packages come from the next repository' => [
            [['exclude' => ['vendor/n*']] + $first], ['vendor/news' => ['packagist.org'], 'vendor/other' => ['first']], ['first' => 1, 'Packagist.org' => 1],
        ];
        yield 'packages that are not listed come from the next repository' => [
            [['only' => ['Vendor/News']] + $first], ['vendor/news' => ['first'], 'vendor/other' => ['packagist.org']], ['first' => 1, 'Packagist.org' => 1],
        ];
        yield 'Packagist can be the first repository' => [
            [$packagist, $first], ['vendor/news' => ['packagist.org'], 'vendor/other' => ['packagist.org']], ['Packagist.org' => 2],
        ];
    }

    /**
     * @param list<array<string, mixed>> $repositories
     * @param array<string, list<string>> $expectedSources
     * @param array<string, int> $expectedCounts
     */
    #[Test]
    #[DataProvider('repositoriesAndSources')]
    public function packagesAreFoundOnceWithTheSourceOfComposer(array $repositories, array $expectedSources, array $expectedCounts): void
    {
        $packagistService = self::createStub(PackagistService::class);
        $packagistService->method('search')->willReturn([
            'packages' => [PackageInfo::named('vendor/news', 'packagist.org'), PackageInfo::named('vendor/other', 'packagist.org')],
            'total' => 2, 'page' => 1, 'perPage' => 15, 'totalPages' => 1, 'isLimited' => false,
        ]);

        $result = $this->createSubject($packagistService, $repositories)->search('news');

        $sources = [];
        foreach ([...$result['localResults'], ...$result['packagistResults']['packages']] as $package) {
            self::assertArrayNotHasKey($package->name, $sources);
            $sources[$package->name] = [$package->source, ...$package->otherSources];
        }
        ksort($sources);
        self::assertSame($expectedSources, $sources);
        self::assertSame($expectedCounts, array_column($result['sources'], 'count', 'label'));
        self::assertSame([], $result['failures']);
    }

    /**
     * @param list<array<string, mixed>> $repositories
     */
    private function createSubject(PackagistService $packagistService, array $repositories = [
        ['label' => 'broken', 'url' => 'https://broken.example.com'],
        ['label' => 'works', 'url' => 'https://works.example.com'],
    ]): PackageSearchService
    {
        $repositoryService = self::createStub(RepositoryService::class);
        $repositoryService->method('listRepositories')->willReturn(array_map(
            static fn(array $repository): array => $repository + ['name' => '', 'type' => 'composer', 'canonical' => true, 'only' => [], 'exclude' => []],
            $repositories
        ));
        $cache = self::createStub(FrontendInterface::class);
        $cache->method('get')->willReturn(false);
        $two = '{"packages":{"vendor/news":{"1.0.0":{"version":"1.0.0"}},"vendor/other":{"1.0.0":{"version":"1.0.0"}}}}';
        $requestFactory = new RecordingRequestFactory([
            'https://broken.example.com/packages.json' => new Response(401),
            'https://works.example.com/packages.json' => new Response(200, [], '{"packages":{"vendor/news":{"1.0.0":{"version":"1.0.0"}}}}'),
            'https://first.example.com/packages.json' => new Response(200, [], $two),
            'https://second.example.com/packages.json' => new Response(200, [], $two),
        ]);

        return new PackageSearchService($packagistService, $repositoryService, new RepositoryClient($requestFactory, $repositoryService), $cache, new NullLogger());
    }
}

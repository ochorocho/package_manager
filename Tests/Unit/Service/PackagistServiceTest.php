<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use GuzzleHttp\Psr7\Response;
use Ochorocho\PackageManager\Exception\SearchFailedException;
use Ochorocho\PackageManager\Service\PackagistService;
use Ochorocho\PackageManager\Service\RepositoryService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\RecordingRequestFactory;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\Backend\TransientMemoryBackend;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackagistServiceTest extends UnitTestCase
{
    protected bool $resetSingletonInstances = true;

    private const SEARCH_URL = 'https://packagist.org/search.json?q=news&per_page=15&page=2';
    private const PACKAGE_URL = 'https://packagist.org/packages/a/b.json';

    #[Test]
    public function searchResultIsPaginatedAndCached(): void
    {
        $requestFactory = new RecordingRequestFactory([
            self::SEARCH_URL => $this->json(['results' => [['name' => 'a/b', 'description' => 'News']], 'total' => 31]),
        ]);
        $subject = $this->createSubject($requestFactory);

        $result = $subject->search('news', 2);

        self::assertSame('a/b', $result['packages'][0]->name);
        self::assertSame([31, 2, 3], [$result['total'], $result['page'], $result['totalPages']]);
        self::assertEquals($result, $subject->search('news', 2));
        self::assertCount(1, $requestFactory->requests);
    }

    #[Test]
    public function pagesThatPackagistDoesNotReturnAreNotOffered(): void
    {
        $requestFactory = new RecordingRequestFactory([self::SEARCH_URL => $this->json(['results' => [['name' => 'a/b']], 'total' => 4440])]);

        $result = $this->createSubject($requestFactory)->search('news', 2);

        self::assertSame([4440, 20, true], [$result['total'], $result['totalPages'], $result['isLimited']]);
    }

    #[Test]
    public function allResultsAreLoadedOnceAndCached(): void
    {
        $requestFactory = new RecordingRequestFactory([
            self::allUrl(1) => $this->json(['results' => [['name' => 'a/a'], ['name' => 'a/b']], 'total' => 120]),
            // The order can change between two requests.
            self::allUrl(2) => $this->json(['results' => [['name' => 'a/b'], ['name' => 'a/c']], 'total' => 120]),
        ]);
        $subject = $this->createSubject($requestFactory);

        $result = $subject->searchAll('news', 'typo3-cms-extension');

        self::assertSame(['a/a', 'a/b', 'a/c'], array_column($result['packages'], 'name'));
        self::assertFalse($result['isLimited']);
        self::assertEquals($result, $subject->searchAll('news', 'typo3-cms-extension'));
        self::assertCount(2, $requestFactory->requests);
    }

    #[Test]
    public function noMoreThanThreePagesAreRequestedForAllResults(): void
    {
        $page = $this->json(['results' => [['name' => 'a/a']], 'total' => 4440]);
        $requestFactory = new RecordingRequestFactory([self::allUrl(1) => $page, self::allUrl(2) => $page, self::allUrl(3) => $page]);

        self::assertTrue($this->createSubject($requestFactory)->searchAll('news', 'typo3-cms-extension')['isLimited']);
        self::assertCount(3, $requestFactory->requests);
    }

    #[Test]
    public function allResultsFailIfOnePageFails(): void
    {
        $requestFactory = new RecordingRequestFactory([
            self::allUrl(1) => $this->json(['results' => [['name' => 'a/a']], 'total' => 120]),
            self::allUrl(2) => new Response(503),
        ]);

        $this->expectException(SearchFailedException::class);

        $this->createSubject($requestFactory)->searchAll('news', 'typo3-cms-extension');
    }

    private static function allUrl(int $page): string
    {
        return 'https://packagist.org/search.json?q=news&per_page=100&page=' . $page . '&type=typo3-cms-extension';
    }

    /**
     * The cache survives an update of the extension.
     */
    #[Test]
    public function cachedResultOfAnOlderVersionIsNotUsed(): void
    {
        $cache = $this->createCache();
        $cache->set('packagist_search_' . md5('news_2_'), ['packages' => [], 'total' => 0]);
        $requestFactory = new RecordingRequestFactory([self::SEARCH_URL => $this->json(['results' => [['name' => 'a/b']], 'total' => 16])]);

        self::assertCount(1, $this->createSubject($requestFactory, $cache)->search('news', 2)['packages']);
    }

    #[Test]
    public function versionsAndSuggestionsNeedOneRequest(): void
    {
        $requestFactory = new RecordingRequestFactory([
            self::PACKAGE_URL => $this->json(['package' => ['versions' => [
                'dev-main' => ['suggest' => ['dev/only' => 'No release']],
                '1.0.x-dev' => [],
                '1.0.0' => ['time' => '2026-01-01', 'require' => ['php' => '^8.2', 'typo3/cms-core' => '^14'], 'suggest' => ['c/d' => 'More']],
            ]]]),
        ]);
        $subject = $this->createSubject($requestFactory);

        self::assertSame(
            ['version' => '1.0.0', 'time' => '2026-01-01', 'php' => '^8.2', 'typo3' => '^14', 'extensions' => ['typo3/cms-core' => '^14']],
            $subject->getPackageVersions('a/b')['1.0.0']
        );
        self::assertSame(['1.0.0', 'dev-main', '1.0.x-dev'], array_keys($subject->getPackageVersions('a/b')));
        self::assertSame(['c/d' => 'More'], $subject->getPackageSuggestions('a/b'));
        self::assertCount(1, $requestFactory->requests);
    }

    #[Test]
    public function disabledPackagistIsNotAsked(): void
    {
        $requestFactory = new RecordingRequestFactory([]);

        self::assertSame(0, $this->createSubject($requestFactory, isEnabled: false)->search('news')['total']);
        self::assertCount(0, $requestFactory->requests);
    }

    #[Test]
    public function failedSearchIsReportedAndNotCached(): void
    {
        $requestFactory = new RecordingRequestFactory([self::SEARCH_URL => new Response(503)]);
        $subject = $this->createSubject($requestFactory);

        foreach ([1, 2] as $expectedRequests) {
            try {
                $subject->search('news', 2);
                self::fail('The search should fail');
            } catch (SearchFailedException $e) {
                self::assertSame(503, $e->httpStatus);
                self::assertCount($expectedRequests, $requestFactory->requests);
            }
        }
    }

    private function createSubject(RecordingRequestFactory $requestFactory, ?VariableFrontend $cache = null, bool $isEnabled = true): PackagistService
    {
        $repositoryService = self::createStub(RepositoryService::class);
        $repositoryService->method('isPackagistEnabled')->willReturn($isEnabled);

        return new PackagistService($requestFactory, $cache ?? $this->createCache(), $repositoryService);
    }

    private function createCache(): VariableFrontend
    {
        $backend = new TransientMemoryBackend();
        $cache = new VariableFrontend('package_manager', $backend);
        $backend->setCache($cache);

        return $cache;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data): Response
    {
        return new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
    }
}

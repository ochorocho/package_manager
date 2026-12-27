<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Search;

use GuzzleHttp\Psr7\Response;
use Ochorocho\PackageManager\Exception\SearchFailedException;
use Ochorocho\PackageManager\Http\RepositoryClient;
use Ochorocho\PackageManager\Search\ComposerRepoSearchProvider;
use Ochorocho\PackageManager\Service\RepositoryService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\RecordingRequestFactory;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ComposerRepoSearchProviderTest extends UnitTestCase
{
    #[Test]
    public function credentialsAreNotSentToTheHostOfAnAbsoluteMetadataUrl(): void
    {
        $requestFactory = new RecordingRequestFactory([
            'https://repo.example.com/packages.json' => $this->json([
                'packages' => [],
                'metadata-url' => 'https://other.example.org/p2/%package%.json',
                'available-packages' => ['vendor/package'],
            ]),
            'https://other.example.org/p2/vendor/package.json' => $this->json([
                'packages' => ['vendor/package' => [['name' => 'vendor/package', 'version' => '1.0.0']]],
            ]),
        ]);

        $packages = $this->createSubject($requestFactory)->search('package');

        self::assertSame('1.0.0', $packages[0]->version);
        self::assertSame([
            'https://repo.example.com/packages.json' => 'secret',
            'https://other.example.org/p2/vendor/package.json' => '',
        ], $requestFactory->getSentHeaders('PRIVATE-TOKEN'));
    }

    #[Test]
    public function credentialsAreNotSentToTheTargetOfARedirect(): void
    {
        $requestFactory = new RecordingRequestFactory([
            'https://repo.example.com/packages.json' => new Response(302, ['Location' => '/moved/packages.json']),
            'https://repo.example.com/moved/packages.json' => new Response(302, ['Location' => 'https://other.example.org/packages.json']),
            'https://other.example.org/packages.json' => $this->json(['packages' => ['vendor/package' => ['1.0.0' => ['version' => '1.0.0']]]]),
        ]);

        self::assertCount(1, $this->createSubject($requestFactory)->search('package'));
        self::assertSame([
            'https://repo.example.com/packages.json' => 'secret',
            'https://repo.example.com/moved/packages.json' => 'secret',
            'https://other.example.org/packages.json' => '',
        ], $requestFactory->getSentHeaders('PRIVATE-TOKEN'));
    }

    #[Test]
    public function endlessRedirectIsStopped(): void
    {
        $url = 'https://repo.example.com/packages.json';
        $requestFactory = new RecordingRequestFactory([$url => new Response(302, ['Location' => $url])]);

        try {
            $this->createSubject($requestFactory)->search('package');
            self::fail('The search should fail');
        } catch (SearchFailedException) {
            self::assertCount(6, $requestFactory->requests);
        }
    }

    #[Test]
    public function packageWithoutMetadataIsListedByName(): void
    {
        $requestFactory = new RecordingRequestFactory([
            'https://repo.example.com/packages.json' => $this->json([
                'metadata-url' => '/p2/%package%.json',
                'available-packages' => ['vendor/package'],
            ]),
        ]);

        self::assertSame('vendor/package', $this->createSubject($requestFactory)->search('package')[0]->name);
    }

    #[Test]
    public function failedRequestIsNoEmptyResult(): void
    {
        $requestFactory = new RecordingRequestFactory(['https://repo.example.com/packages.json' => new Response(401)]);

        try {
            $this->createSubject($requestFactory)->search('package');
            self::fail('The search should fail');
        } catch (SearchFailedException $e) {
            self::assertSame(401, $e->httpStatus);
        }
    }

    #[Test]
    #[TestWith(['<html>Login</html>'])]
    #[TestWith(['{"metadata-url":"/p2/%package%.json"}'])]
    public function repositoryThatCanNotBeSearchedIsAFailure(string $body): void
    {
        $this->expectException(SearchFailedException::class);

        $this->createSubject(new RecordingRequestFactory(['https://repo.example.com/packages.json' => new Response(200, [], $body)]))->search('package');
    }

    #[Test]
    public function emptyRepositoryIsNoFailure(): void
    {
        $requestFactory = new RecordingRequestFactory(['https://repo.example.com/packages.json' => $this->json(['packages' => []])]);

        self::assertSame([], $this->createSubject($requestFactory)->search('package'));
    }

    private function createSubject(RecordingRequestFactory $requestFactory): ComposerRepoSearchProvider
    {
        $repositoryService = self::createStub(RepositoryService::class);
        $repositoryService->method('getAuthHeadersForUrl')->willReturnCallback(
            static fn(string $url): array => str_starts_with($url, 'https://repo.example.com/') ? ['PRIVATE-TOKEN' => 'secret'] : []
        );
        $cache = self::createStub(FrontendInterface::class);
        $cache->method('get')->willReturn(false);

        return new ComposerRepoSearchProvider(
            'test',
            'https://repo.example.com',
            new RepositoryClient($requestFactory, $repositoryService),
            $cache,
            new NullLogger()
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data): Response
    {
        return new Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
    }
}

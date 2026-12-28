<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Ochorocho\PackageManager\Dto\AuthType;
use Ochorocho\PackageManager\Dto\CredentialStatus;
use Ochorocho\PackageManager\Service\CredentialCheck;
use Ochorocho\PackageManager\Service\RepositoryService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\RecordingRequestFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class CredentialCheckTest extends UnitTestCase
{
    /**
     * @return iterable<string, array{AuthType, string, mixed, string}>
     */
    public static function endpoints(): iterable
    {
        yield 'GitHub' => [AuthType::GithubOauth, 'github.com', 'secret', 'https://api.github.com/user'];
        yield 'GitHub Enterprise' => [AuthType::GithubOauth, 'git.example.com', 'secret', 'https://git.example.com/api/v3/user'];
        yield 'GitLab OAuth' => [AuthType::GitlabOauth, 'gitlab.com', 'secret', 'https://gitlab.com/api/v4/user'];
        yield 'GitLab token' => [AuthType::GitlabToken, 'git.example.com:8443', 'secret', 'https://git.example.com:8443/api/v4/user'];
        yield 'Forgejo' => [AuthType::ForgejoToken, 'codeberg.org', ['username' => 'a', 'token' => 'secret'], 'https://codeberg.org/api/v1/user'];
        yield 'Bitbucket' => [AuthType::BitbucketOauth, 'bitbucket.org', ['consumer-key' => 'a', 'consumer-secret' => 'secret'], 'https://bitbucket.org/site/oauth2/access_token'];
    }

    #[Test]
    #[DataProvider('endpoints')]
    public function apiIsAskedForTheStatus(AuthType $type, string $host, mixed $entry, string $url): void
    {
        $answers = [
            [new Response(200), CredentialStatus::Valid],
            [new Response(401), CredentialStatus::Invalid],
            [new Response(403), CredentialStatus::Unclear],
            [new Response(429), CredentialStatus::Unclear],
            [new Response(302, ['Location' => 'https://other.example.org/']), CredentialStatus::Unclear],
            [new Response(503), CredentialStatus::Unreachable],
            [new ConnectException('Timeout', new Request('GET', $url)), CredentialStatus::Unreachable],
        ];
        foreach ($answers as [$answer, $expected]) {
            $requestFactory = new RecordingRequestFactory([$url => $answer]);

            self::assertSame($expected, $this->createSubject($requestFactory, $entry)->check($type, $host));
            self::assertSame([$url], array_keys($requestFactory->getSentHeaders('Authorization')));
        }
    }

    /**
     * @return iterable<string, array{ResponseInterface, ResponseInterface, CredentialStatus}>
     */
    public static function repositoryAnswers(): iterable
    {
        yield 'private repository' => [new Response(200), new Response(401), CredentialStatus::Valid];
        yield 'private repository that looks missing' => [new Response(200), new Response(404), CredentialStatus::Valid];
        yield 'public repository' => [new Response(200), new Response(200), CredentialStatus::NotCheckable];
        yield 'failure without credentials' => [new Response(200), new Response(503), CredentialStatus::Unclear];
        yield 'wrong credentials' => [new Response(401), new Response(401), CredentialStatus::Invalid];
        yield 'missing permission' => [new Response(403), new Response(401), CredentialStatus::Unclear];
        yield 'server error' => [new Response(500), new Response(401), CredentialStatus::Unreachable];
    }

    #[Test]
    #[DataProvider('repositoryAnswers')]
    public function repositoryOfTheHostIsUsedForOtherTypes(ResponseInterface $withCredentials, ResponseInterface $without, CredentialStatus $expected): void
    {
        $requestFactory = self::createStub(RequestFactory::class);
        $requestFactory->method('request')->willReturnCallback(static function (string $url, string $method, array $options) use ($withCredentials, $without): ResponseInterface {
            $client = new Client(['handler' => static fn(RequestInterface $request) => Create::promiseFor($request->hasHeader('Authorization') ? $withCredentials : $without)]);
            self::assertSame('https://example.com/satis/packages.json', $url);
            return $client->request($method, $url, $options);
        });

        self::assertSame($expected, $this->createSubject($requestFactory, ['username' => 'a', 'password' => 'b'])->check(AuthType::HttpBasic, 'example.com'));
    }

    #[Test]
    #[TestWith([AuthType::HttpBasic, 'other.example.com', ['username' => 'a', 'password' => 'b']])]
    #[TestWith([AuthType::Bearer, 'insecure.example.com', 'secret'])]
    #[TestWith([AuthType::BitbucketOauth, 'git.example.com', ['consumer-key' => 'a', 'consumer-secret' => 'b']])]
    #[TestWith([AuthType::GithubOauth, 'github.com', null])]
    public function nothingIsSentWithoutASuitableUrl(AuthType $type, string $host, mixed $entry): void
    {
        $requestFactory = new RecordingRequestFactory([]);

        self::assertSame(CredentialStatus::NotCheckable, $this->createSubject($requestFactory, $entry)->check($type, $host));
        self::assertCount(0, $requestFactory->requests);
    }

    private function createSubject(RequestFactory $requestFactory, mixed $entry): CredentialCheck
    {
        $repositoryService = self::createStub(RepositoryService::class);
        $repositoryService->method('getAuthEntry')->willReturn($entry);
        $repositoryService->method('listRepositories')->willReturn(array_map(
            static fn(string $type, string $url): array => ['name' => 'a', 'label' => 'a', 'type' => $type, 'url' => $url, 'canonical' => true, 'only' => [], 'exclude' => []],
            ['vcs', 'composer', 'composer'],
            ['https://example.com/a.git', 'http://insecure.example.com', 'https://example.com/satis/']
        ));

        return new CredentialCheck($requestFactory, $repositoryService);
    }
}

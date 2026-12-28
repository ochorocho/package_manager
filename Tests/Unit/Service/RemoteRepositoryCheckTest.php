<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Cli\GitRunner;
use Ochorocho\PackageManager\Dto\RepositoryProblem;
use Ochorocho\PackageManager\Http\RepositoryClient;
use Ochorocho\PackageManager\Service\RemoteRepositoryCheck;
use Ochorocho\PackageManager\Service\RepositoryService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\RecordingRequestFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseInterface;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class RemoteRepositoryCheckTest extends UnitTestCase
{
    private const PACKAGES_JSON = 'https://example.com/satis/packages.json';
    private const GIT_REFS = 'https://example.com/a.git/info/refs?service=git-upload-pack';
    private const GIT_HEADERS = ['Content-Type' => 'application/x-git-upload-pack-advertisement'];

    /**
     * @return iterable<string, array{string, string, array<string, ResponseInterface|\Throwable>, RepositoryProblem|null}>
     */
    public static function answers(): iterable
    {
        $composer = ['composer', 'https://example.com/satis/'];
        yield 'Composer repository' => [...$composer, [self::PACKAGES_JSON => new Response(200, [], '{"packages":[]}')], null];
        yield 'URL of packages.json' => ['composer', self::PACKAGES_JSON, [self::PACKAGES_JSON => new Response(200, [], '{"metadata-url":"/p2/%package%.json"}')], null];
        yield 'other JSON' => [...$composer, [self::PACKAGES_JSON => new Response(200, [], '{"a":1}')], RepositoryProblem::NoComposerRepository];
        yield 'website' => [...$composer, [self::PACKAGES_JSON => new Response(200, [], '<html>')], RepositoryProblem::NoComposerRepository];
        yield 'missing' => [...$composer, [], RepositoryProblem::NotFound];
        yield 'login required' => [...$composer, [self::PACKAGES_JSON => new Response(401)], RepositoryProblem::LoginRequired];
        yield 'server error' => [...$composer, [self::PACKAGES_JSON => new Response(503)], RepositoryProblem::Unreachable];
        yield 'timeout' => [...$composer, [self::PACKAGES_JSON => new ConnectException('Timeout', new Request('GET', self::PACKAGES_JSON))], RepositoryProblem::Unreachable];

        $git = ['vcs', 'https://example.com/a.git'];
        yield 'Git repository' => [...$git, [self::GIT_REFS => new Response(200, self::GIT_HEADERS)], null];
        yield 'Git repository after a redirect' => ['vcs', 'https://example.com/a', [
            'https://example.com/a/info/refs?service=git-upload-pack' => new Response(301, ['Location' => self::GIT_REFS]),
            self::GIT_REFS => new Response(200, self::GIT_HEADERS),
        ], null];
        yield 'no Git repository' => [...$git, [self::GIT_REFS => new Response(200, ['Content-Type' => 'text/html'])], RepositoryProblem::NoGitRepository];
        yield 'private Git repository' => [...$git, [self::GIT_REFS => new Response(401)], RepositoryProblem::LoginRequired];
        yield 'local directory' => ['path', 'packages/*', [], null];
    }

    /**
     * @param array<string, ResponseInterface|\Throwable> $responses
     */
    #[Test]
    #[DataProvider('answers')]
    public function reasonIsFoundForTheAnswerOfTheServer(string $type, string $url, array $responses, ?RepositoryProblem $expected): void
    {
        $gitRunner = $this->createMock(GitRunner::class);
        $gitRunner->expects(self::never())->method('readRemote');
        $client = new RepositoryClient(new RecordingRequestFactory($responses), self::createStub(RepositoryService::class));

        self::assertSame($expected, (new RemoteRepositoryCheck($client, $gitRunner))->findProblem($type, $url));
    }

    #[Test]
    #[TestWith([true, '', null])]
    #[TestWith([false, 'git@example.com: Permission denied (publickey).', RepositoryProblem::LoginRequired])]
    #[TestWith([false, "Host key verification failed.\nfatal: Could not read from remote repository.", RepositoryProblem::UnknownHostKey])]
    #[TestWith([false, 'ERROR: Repository not found.', RepositoryProblem::NotFound])]
    #[TestWith([false, 'ssh: connect to host example.com port 22: Connection timed out', RepositoryProblem::Unreachable])]
    public function gitIsAskedForSshUrls(bool $success, string $error, ?RepositoryProblem $expected): void
    {
        $gitRunner = $this->createMock(GitRunner::class);
        $gitRunner->expects(self::once())->method('readRemote')->with('git@example.com:a/b.git')
            ->willReturn(new CliResult($success, '', $error, $success ? 0 : 128));
        $client = new RepositoryClient(new RecordingRequestFactory([]), self::createStub(RepositoryService::class));

        self::assertSame($expected, (new RemoteRepositoryCheck($client, $gitRunner))->findProblem('vcs', 'git@example.com:a/b.git'));
    }
}

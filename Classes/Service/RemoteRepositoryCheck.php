<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use GuzzleHttp\Exception\GuzzleException;
use Ochorocho\PackageManager\Cli\GitRunner;
use Ochorocho\PackageManager\Dto\RepositoryProblem;
use Ochorocho\PackageManager\Http\RepositoryClient;
use Psr\Http\Message\ResponseInterface;

/**
 * Checks whether a remote repository is available with the stored credentials
 *
 * The notation is checked before, see RepositoryRules. Only a reason is
 * returned, never the answer of the server.
 */
class RemoteRepositoryCheck
{
    private const COMPOSER_KEYS = ['packages', 'includes', 'provider-includes', 'providers-url', 'providers-lazy-url', 'metadata-url'];
    private const GIT_CONTENT_TYPE = 'application/x-git-upload-pack-advertisement';

    /**
     * Messages of Git and SSH
     */
    private const GIT_ERRORS = [
        '/host key verification failed/i' => RepositoryProblem::UnknownHostKey,
        '/permission denied|authentication failed|access denied/i' => RepositoryProblem::LoginRequired,
        '/not found|does not exist|does not appear to be a git repository/i' => RepositoryProblem::NotFound,
    ];

    public function __construct(
        private readonly RepositoryClient $client,
        private readonly GitRunner $gitRunner,
    ) {}

    /**
     * @return RepositoryProblem|null Null if it is available, or not remote
     */
    public function findProblem(string $type, string $url): ?RepositoryProblem
    {
        return match (true) {
            $type === 'composer' => $this->checkComposer($url),
            $type === 'vcs' && preg_match('#^https://#i', $url) === 1 => $this->checkGit($url),
            $type === 'vcs' => $this->checkGitWithSsh($url),
            default => null,
        };
    }

    private function checkComposer(string $url): ?RepositoryProblem
    {
        try {
            $response = $this->client->get(RepositoryClient::getPackagesJsonUrl($url));
            $problem = $this->findHttpProblem($response);
            if ($problem !== null) {
                return $problem;
            }
            $data = json_decode((string)$response->getBody(), true);
        } catch (GuzzleException|\RuntimeException) {
            return RepositoryProblem::Unreachable;
        }

        return is_array($data) && array_intersect(self::COMPOSER_KEYS, array_keys($data)) !== []
            ? null
            : RepositoryProblem::NoComposerRepository;
    }

    /**
     * The first request of "git clone". Subversion and Mercurial can't be confirmed.
     */
    private function checkGit(string $url): ?RepositoryProblem
    {
        try {
            $response = $this->client->getFromGit(rtrim($url, '/') . '/info/refs?service=git-upload-pack');
        } catch (GuzzleException|\RuntimeException) {
            return RepositoryProblem::Unreachable;
        }

        return $this->findHttpProblem($response)
            ?? (str_starts_with($response->getHeaderLine('Content-Type'), self::GIT_CONTENT_TYPE) ? null : RepositoryProblem::NoGitRepository);
    }

    private function checkGitWithSsh(string $url): ?RepositoryProblem
    {
        $result = $this->gitRunner->readRemote($url);
        if ($result->success) {
            return null;
        }
        foreach (self::GIT_ERRORS as $pattern => $problem) {
            if (preg_match($pattern, $result->errorOutput) === 1) {
                return $problem;
            }
        }

        return RepositoryProblem::Unreachable;
    }

    private function findHttpProblem(ResponseInterface $response): ?RepositoryProblem
    {
        return match ($response->getStatusCode()) {
            200 => null,
            401, 403 => RepositoryProblem::LoginRequired,
            404, 410 => RepositoryProblem::NotFound,
            default => RepositoryProblem::Unreachable,
        };
    }
}

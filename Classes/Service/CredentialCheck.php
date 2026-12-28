<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use GuzzleHttp\Exception\GuzzleException;
use Ochorocho\PackageManager\Dto\AuthType;
use Ochorocho\PackageManager\Dto\CredentialStatus;
use Ochorocho\PackageManager\Http\RepositoryClient;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * Asks the server of stored credentials whether it accepts them
 *
 * They are only sent over HTTPS and to their own host, redirects are not
 * followed. Only the status is returned, never the answer of the server.
 */
class CredentialCheck
{
    private const TIMEOUT = 10;
    private const GITHUB = 'github.com';
    private const BITBUCKET = 'bitbucket.org';

    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly RepositoryService $repositoryService,
    ) {}

    public function check(AuthType $type, string $host): CredentialStatus
    {
        $entry = $this->repositoryService->getAuthEntry($type, $host);
        if ($type === AuthType::BitbucketOauth) {
            return $host === self::BITBUCKET && is_array($entry) ? $this->checkBitbucket($entry) : CredentialStatus::NotCheckable;
        }

        $headers = $type->createHttpHeaders($entry);
        if ($headers === []) {
            return CredentialStatus::NotCheckable;
        }
        // These answer with the account of a token, so never without a valid one.
        $url = match ($type) {
            // The API of github.com has its own host, Composer uses the credentials there as well.
            AuthType::GithubOauth => $host === self::GITHUB ? 'https://api.github.com/user' : 'https://' . $host . '/api/v3/user',
            AuthType::GitlabOauth, AuthType::GitlabToken => 'https://' . $host . '/api/v4/user',
            AuthType::ForgejoToken => 'https://' . $host . '/api/v1/user',
            default => null,
        };

        return $url !== null ? $this->request('GET', $url, ['headers' => $headers]) : $this->checkWithRepository($host, $headers);
    }

    /**
     * @param array<mixed> $entry
     */
    private function checkBitbucket(#[\SensitiveParameter] array $entry): CredentialStatus
    {
        return $this->request('POST', 'https://' . self::BITBUCKET . '/site/oauth2/access_token', [
            'auth' => [(string)($entry['consumer-key'] ?? ''), (string)($entry['consumer-secret'] ?? '')],
            'form_params' => ['grant_type' => 'client_credentials'],
        ], [400, 401]);
    }

    /**
     * There is no common URL for these types, so a Composer repository of the
     * host is used. If it is public, it says nothing about the credentials.
     *
     * @param array<string, string> $headers
     */
    private function checkWithRepository(string $host, #[\SensitiveParameter] array $headers): CredentialStatus
    {
        $url = $this->findComposerRepository($host);
        if ($url === null) {
            return CredentialStatus::NotCheckable;
        }
        $status = $this->request('GET', $url, ['headers' => $headers]);
        if ($status !== CredentialStatus::Valid) {
            return $status;
        }

        return match ($this->request('GET', $url, [], [401, 403, 404])) {
            CredentialStatus::Invalid => CredentialStatus::Valid,
            CredentialStatus::Valid => CredentialStatus::NotCheckable,
            default => CredentialStatus::Unclear,
        };
    }

    private function findComposerRepository(string $host): ?string
    {
        foreach ($this->repositoryService->listRepositories() as $repository) {
            $parts = parse_url($repository['url']);
            // Credentials in the URL would be used instead of the stored ones.
            if ($repository['type'] !== 'composer' || !is_array($parts) || isset($parts['user'])) {
                continue;
            }
            $repositoryHost = strtolower($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
            if (strtolower($parts['scheme'] ?? '') === 'https' && $repositoryHost === $host) {
                return RepositoryClient::getPackagesJsonUrl($repository['url']);
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<int> $rejected Status codes for wrong credentials. Not 403, which can be a limit or a missing permission.
     */
    private function request(string $method, string $url, #[\SensitiveParameter] array $options, array $rejected = [401]): CredentialStatus
    {
        try {
            $statusCode = $this->requestFactory->request($url, $method, array_replace_recursive([
                'timeout' => self::TIMEOUT,
                'allow_redirects' => false,
                'http_errors' => false,
                'stream' => true,
                'headers' => ['Accept' => 'application/json', 'User-Agent' => RepositoryClient::USER_AGENT],
            ], $options))->getStatusCode();
        } catch (GuzzleException) {
            // The message can contain parts of the request.
            return CredentialStatus::Unreachable;
        }

        return match (true) {
            $statusCode === 200 => CredentialStatus::Valid,
            in_array($statusCode, $rejected, true) => CredentialStatus::Invalid,
            $statusCode >= 500 => CredentialStatus::Unreachable,
            default => CredentialStatus::Unclear,
        };
    }
}

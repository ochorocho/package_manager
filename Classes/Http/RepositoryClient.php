<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Http;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Ochorocho\PackageManager\Service\RepositoryService;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * Requests to Composer repositories with the credentials of the project
 *
 * A repository decides which URLs are requested next. So the credentials are
 * looked up again for every URL, including redirects, which Guzzle would
 * follow with headers such as PRIVATE-TOKEN still set.
 */
class RepositoryClient
{
    public const USER_AGENT = 'TYPO3-PackageManager';
    private const MAX_REDIRECTS = 5;
    private const TIMEOUT = 15;

    public function __construct(
        private readonly RequestFactory $requestFactory,
        private readonly RepositoryService $repositoryService,
    ) {}

    /**
     * @throws \RuntimeException if there are too many redirects or the URL is not HTTP
     */
    public function get(string $url): ResponseInterface
    {
        return $this->request($url, false);
    }

    /**
     * Git servers need other headers for the same credentials. The body is not
     * loaded, for large repositories it has several megabytes.
     *
     * @throws \RuntimeException if there are too many redirects or the URL is not HTTP
     */
    public function getFromGit(string $url): ResponseInterface
    {
        return $this->request($url, true);
    }

    /**
     * The URL in composer.json is the one of packages.json, or of its directory
     */
    public static function getPackagesJsonUrl(string $url): string
    {
        $url = rtrim($url, '/');

        return str_ends_with($url, '.json') ? $url : $url . '/packages.json';
    }

    private function request(string $url, bool $isGit): ResponseInterface
    {
        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            if (preg_match('#^https?://#i', $url) !== 1) {
                throw new \RuntimeException('Not an HTTP URL: ' . $url, 1798327801);
            }
            $response = $this->requestFactory->request($url, 'GET', [
                'timeout' => self::TIMEOUT,
                'allow_redirects' => false,
                'http_errors' => false,
                'stream' => $isGit,
                'headers' => [
                    'Accept' => $isGit ? '*/*' : 'application/json',
                    'User-Agent' => self::USER_AGENT,
                    ...$this->repositoryService->getAuthHeadersForUrl($url, $isGit),
                ],
            ]);
            $location = $response->getHeaderLine('Location');
            if ($location === '' || !in_array($response->getStatusCode(), [301, 302, 303, 307, 308], true)) {
                return $response;
            }
            $url = (string)UriResolver::resolve(new Uri($url), new Uri($location));
        }

        throw new \RuntimeException('Too many redirects: ' . $url, 1798327802);
    }
}

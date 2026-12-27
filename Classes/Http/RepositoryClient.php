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
        for ($redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++) {
            if (preg_match('#^https?://#i', $url) !== 1) {
                throw new \RuntimeException('Not an HTTP URL: ' . $url, 1798327801);
            }
            $response = $this->requestFactory->request($url, 'GET', [
                'timeout' => self::TIMEOUT,
                'allow_redirects' => false,
                'http_errors' => false,
                'headers' => [
                    'Accept' => 'application/json',
                    'User-Agent' => self::USER_AGENT,
                    ...$this->repositoryService->getAuthHeadersForUrl($url),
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

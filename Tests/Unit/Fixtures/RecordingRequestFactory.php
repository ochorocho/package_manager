<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Fixtures;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\RequestFactory;

/**
 * Sends requests through Guzzle, but answers them from a list instead of the network
 */
final readonly class RecordingRequestFactory extends RequestFactory
{
    /**
     * @param array<string, ResponseInterface|\Throwable> $responses By URL, 404 for all others
     * @param \ArrayObject<int, RequestInterface> $requests
     */
    public function __construct(
        private array $responses,
        public \ArrayObject $requests = new \ArrayObject(),
    ) {}

    public function request(string $uri, string $method = 'GET', array $options = [], ?string $context = null): ResponseInterface
    {
        $client = new Client(['handler' => HandlerStack::create(function (RequestInterface $request) {
            $this->requests->append($request);

            $response = $this->responses[(string)$request->getUri()] ?? new Response(404);

            return $response instanceof \Throwable ? Create::rejectionFor($response) : Create::promiseFor($response);
        })]);

        return $client->request($method, $uri, $options);
    }

    /**
     * @return array<string, string> Value of the header by URL
     */
    public function getSentHeaders(string $name): array
    {
        $headers = [];
        foreach ($this->requests as $request) {
            $headers[(string)$request->getUri()] = $request->getHeaderLine($name);
        }

        return $headers;
    }
}

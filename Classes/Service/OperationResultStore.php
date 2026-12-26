<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * Keeps the response of an operation for browsers that lost the connection
 *
 * Proxies and web servers often stop waiting after 60 seconds, while Composer
 * is still running.
 */
class OperationResultStore
{
    private const LIFETIME = 3600;

    public function __construct(
        private readonly OperationLock $operationLock,
        #[Autowire(service: 'cache.package_manager')]
        private readonly FrontendInterface $cache,
    ) {}

    public static function isValidId(string $id): bool
    {
        return preg_match('/^[a-f0-9]{32}$/', $id) === 1;
    }

    /**
     * @param array<string, mixed> $response
     */
    public function save(string $id, array $response): void
    {
        $this->cache->set('operation_' . $id, $response, [], self::LIFETIME);
    }

    /**
     * @return array{state: 'running'|'finished'|'unknown', response: array<string, mixed>|null}
     */
    public function get(string $id): array
    {
        // Checked first: the response is saved after the lock was released
        $isRunning = $this->operationLock->isLocked();
        $response = $this->cache->get('operation_' . $id);
        if (is_array($response)) {
            return ['state' => 'finished', 'response' => $response];
        }

        return ['state' => $isRunning ? 'running' : 'unknown', 'response' => null];
    }
}

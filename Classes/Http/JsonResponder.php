<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Http;

use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Ochorocho\PackageManager\Exception\OperationInProgressException;
use Ochorocho\PackageManager\Service\Labels;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * Creates the answers of all AJAX endpoints
 */
class JsonResponder
{
    public function __construct(
        private readonly Labels $labels,
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public function success(array $data = [], int $status = 200): JsonResponse
    {
        return new JsonResponse(['status' => 'ok', ...$data], $status);
    }

    /**
     * @param string $field Name of the input that is wrong
     */
    public function error(string $message, int $status = 400, string $field = ''): JsonResponse
    {
        return new JsonResponse(['status' => 'error', 'message' => $message, ...($field !== '' ? ['field' => $field] : [])], $status);
    }

    public function invalidPackageName(): JsonResponse
    {
        return $this->error($this->labels->get('error.packageName'));
    }

    /**
     * Turns the expected failures into an error the frontend can show
     *
     * @param callable(): array<string, mixed> $action Returns the data of the answer
     */
    public function run(callable $action, int $status = 200): JsonResponse
    {
        try {
            return $this->success($action(), $status);
        } catch (OperationInProgressException) {
            return $this->error($this->labels->get('error.operationInProgress'), 409);
        } catch (ComposerCommandFailedException|ComposerNotFoundException $e) {
            return $this->error($e->getMessage(), 500);
        }
    }
}

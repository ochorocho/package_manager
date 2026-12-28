<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Http;

use Ochorocho\PackageManager\Dto\Operation;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Dto\OperationState;
use Ochorocho\PackageManager\Service\BackgroundOperationService;
use Ochorocho\PackageManager\Service\ComposerOutputParser;
use Ochorocho\PackageManager\Service\Labels;
use Ochorocho\PackageManager\Service\OperationResult;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * Starts operations for the backend user and describes them for the frontend
 */
class OperationResponder
{
    public function __construct(
        private readonly BackgroundOperationService $operationService,
        private readonly ComposerOutputParser $outputParser,
        private readonly Context $context,
        private readonly JsonResponder $json,
        private readonly Labels $labels,
    ) {}

    public function getCurrent(): JsonResponse
    {
        $operation = $this->operationService->getCurrent();

        return $this->json->success([
            'operation' => $operation === null ? null : $this->describeOperation($operation),
        ]);
    }

    /**
     * Only what the user saw in the preview is executed
     *
     * @param 'require'|'update'|'remove'|'install'|'bump'|'upgrade' $kind
     * @param list<string> $packages
     */
    public function startPreviewed(string $previewId, string $kind, array $packages, OperationOptions $options): JsonResponse
    {
        if ($previewId === '') {
            return $this->json->error($this->labels->get('error.confirmationRequired'));
        }
        if (!$this->operationService->isPreviewed($previewId, $kind, $packages, $options, $this->getUserId())) {
            return $this->json->error($this->labels->get('error.previewOutdated'), 409);
        }

        return $this->start($kind, $packages, false, $options);
    }

    /**
     * @param 'require'|'update'|'remove'|'install'|'reinstall'|'dump-autoload'|'clear-cache'|'bump'|'self-update'|'upgrade'|'upgrade-continue'|'upgrade-wizard'|'reference-index'|'language-packs' $kind
     * @param list<string> $packages
     */
    public function start(string $kind, array $packages, bool $dryRun, OperationOptions $options): JsonResponse
    {
        return $this->json->run(fn(): array => [
            'operation' => $this->describeOperation(
                $this->operationService->start($kind, $packages, $dryRun, $options, $this->getUserId())
            ),
        ], 202);
    }

    /**
     * @return array<string, mixed>
     */
    private function describeOperation(Operation $operation): array
    {
        $result = $operation->result === null ? null : $this->describeResult($operation->result);
        if ($result !== null && $operation->state === OperationState::Aborted) {
            // The first line is the reason, output of the process may follow.
            $result['parsed']['errors'] = [explode("\n", $result['errorOutput'])[0]];
        }

        return [
            'id' => $operation->id,
            'kind' => $operation->kind,
            'packages' => $operation->packages,
            'dryRun' => $operation->dryRun,
            'isDone' => $operation->state->isDone(),
            'isOwn' => $operation->userId === $this->getUserId(),
            'result' => $result,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function describeResult(OperationResult $result): array
    {
        $composer = $result->composer;
        $parsed = $this->outputParser->parse($composer->output, $composer->errorOutput, $composer->success);

        return [
            'status' => $composer->success ? 'ok' : 'error',
            'success' => $composer->success,
            'operation' => $result->kind,
            'packages' => $result->packages,
            'dryRun' => $composer->isDryRun,
            'command' => $composer->command,
            'output' => $result->combinedOutput,
            'errorOutput' => $composer->errorOutput,
            'exitCode' => $composer->exitCode,
            'parsed' => $parsed,
            // Only the packages whose files are replaced
            'localChanges' => array_intersect_key($result->localChanges ?? [], array_column($parsed['operations'], 'action', 'package')),
            'extensionSetupRan' => $result->ranExtensionSetup(),
            'extensionSetupSuccess' => $result->extensionSetupSucceeded(),
            'extensionSetupOutput' => trim(($result->extensionSetup->output ?? '') . "\n" . ($result->extensionSetup->errorOutput ?? '')),
            'cacheFlushRan' => $result->ranCacheFlush(),
            'cacheFlushSuccess' => $result->cacheFlushSucceeded(),
        ];
    }

    private function getUserId(): int
    {
        return (int)$this->context->getPropertyFromAspect('backend.user', 'id', 0);
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\Operation;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Dto\OperationState;
use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Ochorocho\PackageManager\Exception\OperationInProgressException;

/**
 * Runs package operations in their own process, so the time limits of the web
 * server don't apply
 *
 * The process holds the operation lock as long as it lives. A free lock
 * without a result therefore means that the process died.
 */
class BackgroundOperationService
{
    public const COMMAND = 'package-manager:run-operation';
    private const SECONDS_TO_START = 60;
    private const SECONDS_TO_KEEP_RESULT = 86400;
    // Reading the state takes the lock for a moment.
    private const SECONDS_TO_WAIT_FOR_LOCK = 10;

    public function __construct(
        private readonly OperationStore $store,
        private readonly OperationLock $lock,
        private readonly PackageOperationOrchestrator $orchestrator,
        private readonly ComposerRunner $composer,
        private readonly Labels $labels,
    ) {}

    /**
     * @param 'require'|'update'|'remove'|'install'|'reinstall'|'dump-autoload'|'clear-cache'|'bump'|'self-update'|'upgrade'|'upgrade-continue'|'upgrade-wizard'|'reference-index'|'language-packs' $kind
     * @param list<string> $packages Empty to update all packages
     * @throws OperationInProgressException
     */
    public function start(string $kind, array $packages, bool $dryRun, OperationOptions $options, int $userId): Operation
    {
        $operation = new Operation(bin2hex(random_bytes(16)), $kind, $packages, $dryRun, $options, $userId, time());

        $this->lock->run(function () use ($operation): void {
            $current = $this->store->load();
            if ($current !== null && $this->isStarting($current)) {
                throw new OperationInProgressException('Another package operation is about to start.', 1798318011);
            }
            $this->store->save($operation);
        });
        $error = $this->composer->startTypo3([self::COMMAND, $operation->id], $this->store->createLogFile());
        if ($error !== null) {
            $operation = $operation->with(OperationState::Aborted, $this->createFailure($operation, $error));
            $this->store->save($operation);
        }

        return $operation;
    }

    /**
     * True if the last operation is a successful dry run of the same command by the same user
     *
     * @param list<string> $packages
     */
    public function isPreviewed(string $previewId, string $kind, array $packages, OperationOptions $options, int $userId): bool
    {
        $preview = $this->getCurrent();

        return $preview !== null
            && hash_equals($preview->id, $previewId)
            && $preview->dryRun
            && $preview->state === OperationState::Finished
            && $preview->result?->composer->success === true
            && $preview->kind === $kind
            && $preview->packages === $packages
            && (array)$preview->options === (array)$options
            && $preview->userId === $userId;
    }

    /**
     * Run the operation in the current process
     *
     * @return bool False if the operation is not waiting for its start (any more)
     */
    public function run(string $id): bool
    {
        return $this->lock->run(function () use ($id): bool {
            $operation = $this->store->load();
            if ($operation === null || $operation->id !== $id || $operation->state !== OperationState::Starting) {
                return false;
            }
            $operation = $operation->with(OperationState::Running);
            $this->store->save($operation);

            try {
                $result = $this->orchestrator->execute($operation->kind, $operation->packages, $operation->dryRun, $operation->options);
            } catch (ComposerNotFoundException $e) {
                $result = $this->createFailure($operation, $e->getMessage());
            }
            $this->store->save($operation->with(OperationState::Finished, $result));
            return true;
        }, self::SECONDS_TO_WAIT_FOR_LOCK);
    }

    /**
     * The running operation, or the last one for a day
     */
    public function getCurrent(): ?Operation
    {
        $operation = $this->store->load();
        if ($operation !== null && $operation->state->isDone() && time() - $operation->createdAt > self::SECONDS_TO_KEEP_RESULT) {
            return null;
        }
        if ($operation === null || $operation->state->isDone() || $this->isStarting($operation)) {
            return $operation;
        }

        try {
            return $this->lock->run(function (): ?Operation {
                // It may have finished since it was read.
                $operation = $this->store->load();
                if ($operation === null || $operation->state->isDone() || $this->isStarting($operation)) {
                    return $operation;
                }
                $aborted = $operation->with(
                    OperationState::Aborted,
                    $this->createFailure($operation, $this->labels->get($operation->dryRun ? 'operation.aborted.dryRun' : 'operation.aborted') . "\n" . $this->store->getLog())
                );
                $this->store->save($aborted);
                return $aborted;
            });
        } catch (OperationInProgressException) {
            return $operation;
        }
    }

    private function isStarting(Operation $operation): bool
    {
        return $operation->state === OperationState::Starting && time() - $operation->createdAt < self::SECONDS_TO_START;
    }

    private function createFailure(Operation $operation, string $message): OperationResult
    {
        return new OperationResult(
            kind: $operation->kind,
            packages: $operation->packages,
            composer: new ComposerResult(false, '', trim($message), 1, $operation->dryRun),
            extensionSetup: null,
            cacheFlush: null,
            combinedOutput: '',
        );
    }
}

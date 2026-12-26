<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

use Ochorocho\PackageManager\Service\OperationResult;

/**
 * A package operation that runs in the background
 */
final readonly class Operation
{
    /**
     * @param 'require'|'update'|'remove' $kind
     * @param list<string> $packages
     */
    public function __construct(
        public string $id,
        public string $kind,
        public array $packages,
        public bool $dryRun,
        public UpdateOptions $updateOptions,
        public int $userId,
        public int $createdAt,
        public OperationState $state = OperationState::Starting,
        public ?OperationResult $result = null,
    ) {}

    public function with(OperationState $state, ?OperationResult $result = null): self
    {
        return new self(
            $this->id,
            $this->kind,
            $this->packages,
            $this->dryRun,
            $this->updateOptions,
            $this->userId,
            $this->createdAt,
            $state,
            $result
        );
    }
}

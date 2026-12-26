<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

/**
 * Outcome of a finished Composer or TYPO3 CLI process
 */
final readonly class ProcessResult
{
    public function __construct(
        public bool $success,
        public string $output,
        public string $errorOutput,
        public int $exitCode,
        public bool $timedOut = false,
    ) {}

    public static function failure(string $message): self
    {
        return new self(success: false, output: '', errorOutput: $message, exitCode: 1);
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

/**
 * Data transfer object for composer operation results
 */
readonly class ComposerResult
{
    public function __construct(
        public bool $success,
        public string $output,
        public string $errorOutput,
        public int $exitCode,
        public bool $isDryRun,
        public string $command = '',
        public bool $timedOut = false,
    ) {}

    public static function failure(string $message, bool $isDryRun = false): self
    {
        return new self(success: false, output: '', errorOutput: $message, exitCode: 1, isDryRun: $isDryRun);
    }

    public static function fromProcess(ProcessResult $process, string $command, bool $isDryRun = false): self
    {
        return new self(
            success: $process->success,
            output: $process->output,
            errorOutput: $process->errorOutput,
            exitCode: $process->exitCode,
            isDryRun: $isDryRun,
            command: $command,
            timedOut: $process->timedOut,
        );
    }
}

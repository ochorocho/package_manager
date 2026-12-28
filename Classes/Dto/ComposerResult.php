<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

use Ochorocho\PackageManager\Cli\AnsiText;
use Ochorocho\PackageManager\Cli\CliResult;

/**
 * Data transfer object for composer operation results
 *
 * The output contains the colors of a terminal, see AnsiText.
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
    ) {}

    public static function fromCliResult(CliResult $result, string $command = '', bool $isDryRun = false): self
    {
        return new self($result->success, AnsiText::clean($result->output), AnsiText::clean($result->errorOutput), $result->exitCode, $isDryRun, $command);
    }

    public static function failure(string $message): self
    {
        return new self(false, '', $message, 1, false);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'output' => $this->output,
            'errorOutput' => $this->errorOutput,
            'exitCode' => $this->exitCode,
            'isDryRun' => $this->isDryRun,
            'command' => $this->command,
        ];
    }
}

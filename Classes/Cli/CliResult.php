<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Cli;

final readonly class CliResult
{
    public function __construct(
        public bool $success,
        public string $output,
        public string $errorOutput,
        public int $exitCode,
    ) {}
}

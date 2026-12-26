<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Cli;

/**
 * The PHP binary used for Composer and the TYPO3 CLI, or the reason why there is none
 */
final readonly class PhpBinary
{
    public function __construct(
        public ?string $path,
        public ?string $version,
        public bool $isCgi = false,
        public bool $isConfigured = false,
        public bool $matchesWebVersion = true,
        public ?string $error = null,
    ) {}

    public static function unusable(string $error, bool $isConfigured = false): self
    {
        return new self(null, null, isConfigured: $isConfigured, matchesWebVersion: false, error: $error);
    }

    public function isUsable(): bool
    {
        return $this->path !== null;
    }

    /**
     * @return array{path: ?string, version: ?string, isCgi: bool, isConfigured: bool, matchesWebVersion: bool, error: ?string}
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'version' => $this->version,
            'isCgi' => $this->isCgi,
            'isConfigured' => $this->isConfigured,
            'matchesWebVersion' => $this->matchesWebVersion,
            'error' => $this->error,
        ];
    }
}

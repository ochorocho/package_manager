<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

/**
 * PHP binary used to run Composer and the TYPO3 CLI
 */
final readonly class PhpBinary
{
    public function __construct(
        public string $path,
        public string $version,
        /** The binary is no CLI binary and has to be run with a wrapper script */
        public bool $isCgi = false,
        /** Taken from the extension setting instead of the detection */
        public bool $isConfigured = false,
    ) {}

    public function matchesWebVersion(): bool
    {
        return implode('.', array_slice(explode('.', $this->version), 0, 2)) === PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    }

    /**
     * @return array{path: string, version: string, isCgi: bool, isConfigured: bool, matchesWebVersion: bool}
     */
    public function toArray(): array
    {
        return [
            'path' => $this->path,
            'version' => $this->version,
            'isCgi' => $this->isCgi,
            'isConfigured' => $this->isConfigured,
            'matchesWebVersion' => $this->matchesWebVersion(),
        ];
    }
}

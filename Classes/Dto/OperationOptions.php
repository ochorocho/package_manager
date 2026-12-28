<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

final readonly class OperationOptions
{
    /**
     * @param bool $patchOnly Skip minor and major updates, requires Composer 2.8
     * @param bool $minimalChanges Keep dependencies of the given packages where possible
     * @param bool $dev Install new packages for development only
     * @param bool $denyWizard Answer the question of an upgrade wizard with "no"
     */
    public function __construct(
        public bool $patchOnly = false,
        public bool $minimalChanges = false,
        public bool $dev = false,
        public bool $denyWizard = false,
    ) {}
}

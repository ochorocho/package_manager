<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

final class PackageName
{
    /**
     * Same rule as in the Composer schema. No wildcards, options or constraints.
     */
    private const PATTERN = '/^[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$/iD';

    public static function isValid(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1;
    }
}

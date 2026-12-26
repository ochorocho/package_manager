<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

final class VersionConstraint
{
    /**
     * Allowed characters only, Composer checks the syntax. Never starts like an option.
     */
    private const PATTERN = '/^[\w^~<>=!*@.][\w^~<>=!*@.,|+\/# -]{0,99}$/D';

    public static function isValid(string $constraint): bool
    {
        return preg_match(self::PATTERN, $constraint) === 1;
    }
}

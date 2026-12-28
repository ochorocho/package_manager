<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

use Composer\Semver\Semver;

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

    /**
     * A constraint that can not be read allows nothing
     */
    public static function allows(string $constraint, string $version): bool
    {
        try {
            return Semver::satisfies($version, $constraint);
        } catch (\UnexpectedValueException) {
            return false;
        }
    }
}

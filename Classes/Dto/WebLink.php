<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

/**
 * Links from package data: anybody can publish a package with "javascript:"
 */
final class WebLink
{
    /**
     * @return string Empty if it is no http(s) URL
     */
    public static function sanitize(mixed $url): string
    {
        return is_string($url) && preg_match('#^https?://#i', $url) === 1 ? $url : '';
    }
}

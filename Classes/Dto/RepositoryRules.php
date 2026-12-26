<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

/**
 * What the module accepts for repositories and hosts of credentials
 *
 * Whoever needs more, such as a directory outside of the project, can add it
 * to composer.json by hand.
 */
final class RepositoryRules
{
    public const TYPES = ['vcs', 'composer', 'path', 'artifact'];

    private const NAME = '/^[a-zA-Z0-9_-]+$/D';
    private const HOST_NAME = '[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?';
    private const PORT = '(?::[0-9]{1,5})?';

    public static function isValidName(string $name): bool
    {
        return preg_match(self::NAME, $name) === 1;
    }

    /**
     * Host name with optional port, the notation of auth.json
     */
    public static function isValidHost(string $host): bool
    {
        return preg_match('/^' . self::HOST_NAME . self::PORT . '$/Di', $host) === 1;
    }

    public static function isValidUrl(string $type, string $url): bool
    {
        return match ($type) {
            'composer' => self::isRemoteUrl($url, 'https'),
            'vcs' => self::isRemoteUrl($url, 'https|ssh') || self::isScpUrl($url),
            'path', 'artifact' => self::isProjectPath($url),
            default => false,
        };
    }

    private static function isRemoteUrl(string $url, string $schemes): bool
    {
        return preg_match('#^(?:' . $schemes . ')://(?:[^\s/@]+@)?' . self::HOST_NAME . self::PORT . '(?:[/?][^\s]*)?$#Di', $url) === 1;
    }

    /**
     * For example git@github.com:vendor/package.git
     */
    private static function isScpUrl(string $url): bool
    {
        return preg_match('#^[a-z0-9_][a-z0-9_.-]*@' . self::HOST_NAME . ':(?!-)[^\s]+$#Di', $url) === 1;
    }

    /**
     * Relative and without "..". Composer would replace "~" and variables.
     */
    private static function isProjectPath(string $path): bool
    {
        return preg_match('#^[^-/\\\\~$%\s:][^\x00-\x1f:$%]*$#D', $path) === 1
            && !in_array('..', explode('/', str_replace('\\', '/', $path)), true);
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Exception;

/**
 * There is no PHP binary to run Composer and the TYPO3 CLI with
 */
final class PhpBinaryException extends \RuntimeException
{
    public static function notFound(): self
    {
        return new self(sprintf(
            'No PHP CLI binary for PHP %d.%d was found. Set its path in the "phpBinary" setting of the extension "package_manager".',
            PHP_MAJOR_VERSION,
            PHP_MINOR_VERSION
        ), 1798300801);
    }

    public static function invalidSetting(string $path, string $reason): self
    {
        return new self(sprintf(
            'The PHP binary "%s" from the "phpBinary" setting of the extension "package_manager" can\'t be used: %s',
            $path,
            $reason
        ), 1798300802);
    }
}

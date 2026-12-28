<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Cli;

/**
 * Output of a command that was written for a terminal
 */
final class AnsiText
{
    private const COLOR = '\x1b\[[\d;]*m';

    /**
     * Keep only text and colors, as a terminal shows it in the end: a progress
     * bar is written many times into the same line.
     */
    public static function clean(string $output): string
    {
        return (string)preg_replace(
            [
                // Erased or overwritten line
                '/[^\n]*(?:\x1b\[2K|\r(?!\r*\n))/',
                // Cursor movements, window titles and links, also incomplete ones
                '/(?!' . self::COLOR . ')\x1b(?:\[[0-?]*[ -\/]*[@-~]?|\][^\x07\x1b\n]*(?:\x07|\x1b\\\\)?|[^\[\]\n])?/',
                '/[\x00-\x08\x0b-\x1a\x1c-\x1f\x7f]/',
            ],
            '',
            $output
        );
    }

    public static function removeColors(string $output): string
    {
        return (string)preg_replace('/' . self::COLOR . '/', '', $output);
    }
}

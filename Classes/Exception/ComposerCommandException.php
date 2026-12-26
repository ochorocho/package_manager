<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Exception;

use Ochorocho\PackageManager\Dto\ProcessResult;

/**
 * A Composer command that only reads data has failed
 */
final class ComposerCommandException extends \RuntimeException
{
    public static function fromProcess(ProcessResult $process): self
    {
        $message = trim($process->errorOutput) !== '' ? $process->errorOutput : $process->output;
        // Without the usage line that Composer adds, e.g. "show [--all] [--locked] ..."
        $message = preg_replace('/\n\n[a-z-]+ \[-.*$/s', '', trim($message)) ?? $message;
        $message = trim(preg_replace('/^In \w+\.php line \d+:\s*/', '', $message) ?? $message);

        return new self($message !== '' ? $message : sprintf('Composer failed with exit code %d', $process->exitCode), 1798300804);
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\File;

use TYPO3\CMS\Core\Core\Environment;

/**
 * A JSON file of the project, such as composer.json or auth.json
 */
final readonly class JsonFile
{
    private const DEFAULT_INDENTATION = '    ';

    public function __construct(
        private string $path,
    ) {}

    public static function inProject(string $path): self
    {
        return new self(Environment::getProjectPath() . '/' . $path);
    }

    /**
     * @return array<mixed> Empty if the file is missing or invalid
     */
    public function read(): array
    {
        $content = is_file($this->path) ? file_get_contents($this->path) : false;
        $data = $content === false ? null : json_decode($content, true);

        return is_array($data) ? $data : [];
    }

    /**
     * Objects are passed as objects: as arrays, empty ones would be written as "[]".
     *
     * @param callable(\stdClass): void $change
     * @throws \RuntimeException if the file is invalid or can not be written
     */
    public function change(callable $change): void
    {
        $content = is_file($this->path) ? file_get_contents($this->path) : '{}';
        $data = json_decode((string)$content);
        if (!$data instanceof \stdClass) {
            throw new \RuntimeException(sprintf('%s is not readable or contains no valid JSON object', basename($this->path)), 1798327023);
        }

        $change($data);

        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
        );
        if ($json === false) {
            throw new \RuntimeException(sprintf('The change of %s is no valid JSON: %s', basename($this->path), json_last_error_msg()), 1798327201);
        }
        $this->write($this->indentLike((string)$content, $json) . "\n");
    }

    private function indentLike(string $original, string $json): string
    {
        $indentation = preg_match('/^\{\s*?\n([ \t]+)"/', $original, $matches) === 1 ? $matches[1] : self::DEFAULT_INDENTATION;

        return (string)preg_replace_callback(
            '/^(?: {4})+/m',
            static fn(array $match): string => str_repeat($indentation, intdiv(strlen($match[0]), 4)),
            $json
        );
    }

    /**
     * Replaces the file in one step, so an error never leaves half of it.
     * New files are only readable by their owner.
     */
    private function write(string $content): void
    {
        // Replace the target of a symlink, not the link.
        $target = is_link($this->path) ? (string)realpath($this->path) : $this->path;
        $temporaryFile = is_writable(dirname($target)) ? tempnam(dirname($target), '.json') : false;

        try {
            $isWritten = $temporaryFile !== false && $this->canReplace($target, $temporaryFile)
                ? file_put_contents($temporaryFile, $content) === strlen($content) && rename($temporaryFile, $target)
                : file_put_contents($target, $content, LOCK_EX) === strlen($content);
        } finally {
            if ($temporaryFile !== false && is_file($temporaryFile)) {
                unlink($temporaryFile);
            }
        }
        if (!$isWritten) {
            throw new \RuntimeException(sprintf('%s could not be written', basename($this->path)), 1798327024);
        }
    }

    /**
     * Keeps mode and group. The owner can't be kept, so a file of another
     * user is written in place: that user could lose access otherwise.
     */
    private function canReplace(string $target, string $temporaryFile): bool
    {
        if (!is_file($target)) {
            return true;
        }

        return fileowner($target) === fileowner($temporaryFile)
            && (filegroup($target) === filegroup($temporaryFile) || @chgrp($temporaryFile, (int)filegroup($target)))
            && chmod($temporaryFile, (int)fileperms($target) & 0777);
    }
}

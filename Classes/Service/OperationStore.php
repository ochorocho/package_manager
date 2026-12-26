<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\Operation;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Dto\OperationState;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Keeps the current operation in a file, only one runs at a time
 *
 * No cache, as an operation flushes all caches before it is finished.
 */
class OperationStore
{
    private const CLASSES = [Operation::class, OperationState::class, OperationResult::class, OperationOptions::class, ComposerResult::class];

    public function load(): ?Operation
    {
        $content = is_file($this->getPath('operation')) ? file_get_contents($this->getPath('operation')) : false;
        if ($content === false) {
            return null;
        }
        try {
            // Fails if an update of this extension changed the classes.
            $operation = @unserialize($content, ['allowed_classes' => self::CLASSES]);
        } catch (\Throwable) {
            return null;
        }
        return $operation instanceof Operation ? $operation : null;
    }

    public function save(Operation $operation): void
    {
        $path = $this->getPath('operation');
        $this->createFolder();
        // Never let a reader see a half-written file.
        $temporaryPath = $path . '.' . bin2hex(random_bytes(8));
        touch($temporaryPath);
        chmod($temporaryPath, 0600);
        if (file_put_contents($temporaryPath, serialize($operation)) === false || !rename($temporaryPath, $path)) {
            throw new \RuntimeException(sprintf('The operation could not be saved to "%s".', $path), 1798318009);
        }
    }

    /**
     * Receives the output of the process, which is only of interest if it fails
     */
    public function createLogFile(): string
    {
        $this->createFolder();
        $path = $this->getPath('log');
        file_put_contents($path, '');
        chmod($path, 0600);
        return $path;
    }

    public function getLog(): string
    {
        return is_file($this->getPath('log')) ? trim((string)file_get_contents($this->getPath('log'))) : '';
    }

    private function createFolder(): void
    {
        $folder = dirname($this->getPath('operation'));
        if (!is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new \RuntimeException(sprintf('The folder "%s" could not be created.', $folder), 1798318010);
        }
    }

    private function getPath(string $name): string
    {
        return Environment::getVarPath() . '/package_manager/' . $name;
    }
}

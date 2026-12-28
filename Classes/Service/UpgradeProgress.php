<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\File\JsonFile;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Remembers how far an upgrade of TYPO3 came, and how to go back
 *
 * Written by the old version of TYPO3 and read by the new one, so it only
 * contains plain values and no objects.
 */
class UpgradeProgress
{
    public const STEP_COMPOSER = 'composer';
    public const STEP_CACHE = 'cache';
    public const STEP_SETUP = 'setup';
    public const STEP_DONE = 'done';

    private const STEPS = [self::STEP_COMPOSER, self::STEP_CACHE, self::STEP_SETUP, self::STEP_DONE];
    private const FILES = ['composer.json', 'composer.lock'];

    public function __construct(
        private readonly ComposerBinaryProvider $binaryProvider,
    ) {}

    /**
     * Keep copies of the files that Composer changes
     *
     * @param string $from Version of TYPO3 before the upgrade
     * @throws \RuntimeException if there would be no way back
     */
    public function start(string $from): void
    {
        if ($this->isInterrupted($from)) {
            throw new \RuntimeException('Composer was interrupted in the last upgrade. New copies would replace the ones to go back.', 1798480003);
        }
        $folder = $this->getFolder();
        if (!is_dir($folder) && !mkdir($folder, 0700, true) && !is_dir($folder)) {
            throw new \RuntimeException(sprintf('The folder "%s" could not be created.', $folder), 1798480001);
        }
        foreach (self::FILES as $file) {
            // A copy of an earlier upgrade does not belong to this one.
            if (is_file($folder . '/' . $file)) {
                unlink($folder . '/' . $file);
            }
            $this->copy(Environment::getProjectPath() . '/' . $file, $folder . '/' . $file);
        }
        $this->save(['from' => $from, 'step' => self::STEP_COMPOSER, 'isFailed' => false]);
    }

    /**
     * @param self::STEP_* $step
     */
    public function setStep(string $step): void
    {
        $this->save(['step' => $step, 'isFailed' => false]);
    }

    public function fail(): void
    {
        $this->save(['isFailed' => true]);
    }

    public function restoreFiles(): void
    {
        foreach (self::FILES as $file) {
            $this->copy($this->getFolder() . '/' . $file, Environment::getProjectPath() . '/' . $file);
        }
    }

    /**
     * @return array{from: string, step: self::STEP_*, isFailed: bool}|null
     */
    public function load(): ?array
    {
        $data = $this->getFile()->read();
        $step = $data['step'] ?? null;
        if (!is_string($data['from'] ?? null) || !in_array($step, self::STEPS, true)) {
            return null;
        }

        return ['from' => $data['from'], 'step' => $step, 'isFailed' => ($data['isFailed'] ?? false) === true];
    }

    /**
     * Whether Composer runs, or was killed, and left changed files behind. The
     * copies are the only way back then, until the user has restored them.
     *
     * @param string $version Current version of TYPO3. With a new one the packages were upgraded.
     */
    public function isInterrupted(string $version): bool
    {
        $progress = $this->load();
        if ($progress === null || $progress['step'] !== self::STEP_COMPOSER || $progress['isFailed'] || $progress['from'] !== $version) {
            return false;
        }
        foreach (self::FILES as $file) {
            $copy = $this->getFolder() . '/' . $file;
            $current = Environment::getProjectPath() . '/' . $file;
            if (is_file($copy) && (!is_file($current) || hash_file('xxh128', $copy) !== hash_file('xxh128', $current))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Forget the upgrade. The copies stay, in case a problem is found later.
     */
    public function clear(): void
    {
        if (is_file($this->getPath())) {
            unlink($this->getPath());
        }
    }

    /**
     * Commands for the case that the backend does not work any more
     *
     * @return array{continue: list<string>, restore: list<string>}
     */
    public function getCommands(): array
    {
        $project = Environment::getProjectPath();
        $typo3 = $this->relativeTo($project, $this->binaryProvider->getBinDir()) . '/typo3';
        $folder = $this->relativeTo($project, $this->getFolder());

        return [
            'continue' => [
                'cd ' . escapeshellarg($project),
                $typo3 . ' cache:flush',
                $typo3 . ' extension:setup',
            ],
            'restore' => [
                'cd ' . escapeshellarg($project),
                ...array_map(
                    static fn(string $file): string => 'cp ' . escapeshellarg($folder . '/' . $file) . ' ' . $file,
                    array_values(array_filter(self::FILES, static fn(string $file): bool => is_file($project . '/' . $file)))
                ),
                'composer install',
                $typo3 . ' cache:flush',
            ],
        ];
    }

    private function copy(string $source, string $target): void
    {
        if (is_file($source) && !copy($source, $target)) {
            throw new \RuntimeException(sprintf('"%s" could not be copied to "%s".', $source, $target), 1798480002);
        }
    }

    private function relativeTo(string $project, string $path): string
    {
        return str_starts_with($path, $project . '/') ? substr($path, strlen($project) + 1) : $path;
    }

    /**
     * @param array<string, string|bool> $values
     */
    private function save(array $values): void
    {
        $this->getFile()->change(static function (\stdClass $data) use ($values): void {
            foreach ($values as $name => $value) {
                $data->{$name} = $value;
            }
        });
    }

    private function getFile(): JsonFile
    {
        return new JsonFile($this->getPath());
    }

    private function getPath(): string
    {
        return Environment::getVarPath() . '/package_manager/upgrade.json';
    }

    private function getFolder(): string
    {
        return Environment::getVarPath() . '/package_manager/before-upgrade';
    }
}

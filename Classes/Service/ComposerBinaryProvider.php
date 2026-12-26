<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Cli\CliRunner;
use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Ochorocho\PackageManager\File\JsonFile;
use Symfony\Component\Process\ExecutableFinder;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\PathUtility;

/**
 * Finds the Composer binary
 */
class ComposerBinaryProvider
{
    private ?string $path = null;

    public function __construct(
        private readonly Labels $labels,
    ) {}

    /**
     * Resolution order:
     * 1. composer in PATH, unless it is a shell wrapper
     * 2. composer.phar in project root
     * 3. composer.phar in bin-dir, where this module downloads it to
     *
     * @throws ComposerNotFoundException
     */
    public function getPath(): string
    {
        return $this->path ??= $this->find()
            ?? throw new ComposerNotFoundException($this->labels->get('error.composerNotFound'), 1798330007);
    }

    public function isAvailable(): bool
    {
        try {
            $this->getPath();
            return true;
        } catch (ComposerNotFoundException) {
            return false;
        }
    }

    public function getDownloadPath(): string
    {
        return $this->getBinDir() . '/composer.phar';
    }

    /**
     * Whether this module takes care of the binary. Others belong to the
     * system or the project.
     */
    public function isDownloaded(): bool
    {
        return $this->isAvailable() && $this->getPath() === $this->getDownloadPath();
    }

    public function getResolutionMethod(): string
    {
        $path = $this->getPath();
        if ($path === Environment::getProjectPath() . '/composer.phar') {
            return 'Project root (composer.phar)';
        }
        if ($path === $this->getDownloadPath()) {
            return 'Bin directory (composer.phar)';
        }
        return 'System PATH';
    }

    public function getBinDir(): string
    {
        $binDir = JsonFile::inProject('composer.json')->read()['config']['bin-dir'] ?? null;
        $binDir = is_string($binDir) && $binDir !== '' ? rtrim($binDir, '/') : 'vendor/bin';

        return PathUtility::isAbsolutePath($binDir) ? $binDir : Environment::getProjectPath() . '/' . $binDir;
    }

    private function find(): ?string
    {
        $candidates = [
            (new ExecutableFinder())->find('composer'),
            Environment::getProjectPath() . '/composer.phar',
            $this->getDownloadPath(),
        ];
        foreach ($candidates as $candidate) {
            if ($candidate !== null && CliRunner::isPhpScript($candidate)) {
                return $candidate;
            }
        }
        return null;
    }
}

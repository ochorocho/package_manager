<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use TYPO3\CMS\Core\Core\Environment;

/**
 * Checks the directory of a path or artifact repository. If it is missing,
 * Composer can't load the repositories, which blocks all packages.
 *
 * The notation is checked before, see RepositoryRules.
 */
class RepositoryDirectoryCheck
{
    private const WILDCARDS = '/[*?\[{]/';
    private const ARCHIVES = '/\.(zip|tar|tar\.gz|tgz)$/i';

    public function __construct(
        private readonly Labels $labels,
    ) {}

    /**
     * @return string|null What is wrong, null if the directory can be used
     */
    public function findProblem(string $type, string $path): ?string
    {
        if (!$this->isDirectoryType($type)) {
            return null;
        }
        $directory = $this->getPathBeforeWildcard($path);
        if ($type === 'artifact' && $directory !== $path) {
            return $this->labels->get('error.repositoryDirectory.wildcard');
        }

        $projectPath = (string)realpath(Environment::getProjectPath());
        $target = realpath($projectPath . '/' . $directory);
        if ($target === false) {
            return $this->labels->get('error.repositoryDirectory.missing', $directory);
        }
        if (!is_dir($target)) {
            return $this->labels->get('error.repositoryDirectory.file', $directory);
        }
        // A symlink can lead out of the project.
        if (!str_starts_with($target . '/', rtrim($projectPath, '/') . '/')) {
            return $this->labels->get('error.repositoryDirectory.outside', $directory);
        }

        return null;
    }

    /**
     * Whether Composer finds something there. An empty directory is no mistake.
     */
    public function isEmpty(string $type, string $path): bool
    {
        if (!$this->isDirectoryType($type)) {
            return false;
        }
        $directory = Environment::getProjectPath() . '/' . rtrim($path, '/');

        return $type === 'path' ? !$this->hasPackage($directory) : !$this->hasArchive($directory);
    }

    private function hasPackage(string $pattern): bool
    {
        // Not available on all systems, such as Alpine Linux.
        $flags = defined('GLOB_BRACE') ? GLOB_BRACE : 0;

        return (array)glob($pattern . '/composer.json', $flags) !== [];
    }

    private function hasArchive(string $directory): bool
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
            // Skips directories that are not readable
            \RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && preg_match(self::ARCHIVES, $file->getFilename()) === 1) {
                return true;
            }
        }

        return false;
    }

    private function isDirectoryType(string $type): bool
    {
        return in_array($type, ['path', 'artifact'], true);
    }

    private function getPathBeforeWildcard(string $path): string
    {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if (preg_match(self::WILDCARDS, $segment) === 1) {
                return $segments === [] ? '.' : implode('/', $segments);
            }
            $segments[] = $segment;
        }

        return $path;
    }
}

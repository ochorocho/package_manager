<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use TYPO3\CMS\Core\Core\ApplicationContext;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Runs each test in an empty project directory. Needs `$backupEnvironment = true`.
 */
trait TemporaryProjectTrait
{
    private string $projectPath;

    #[Before]
    protected function createProject(): void
    {
        $this->projectPath = sys_get_temp_dir() . '/' . uniqid('package-manager-', true);
        mkdir($this->projectPath . '/public', 0777, true);
        mkdir($this->projectPath . '/var/lock', 0777, true);
        Environment::initialize(
            new ApplicationContext('Testing'),
            true,
            true,
            $this->projectPath,
            $this->projectPath . '/public',
            $this->projectPath . '/var',
            $this->projectPath . '/config',
            $this->projectPath . '/public/index.php',
            'UNIX'
        );
    }

    #[After]
    protected function removeProject(): void
    {
        GeneralUtility::rmdir($this->projectPath, true);
    }

    private function createFile(string $path, string $content, int $mode = 0644): string
    {
        $file = $this->projectPath . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $content);
        chmod($file, $mode);

        return $file;
    }
}

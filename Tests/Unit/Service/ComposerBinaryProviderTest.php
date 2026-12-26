<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ComposerBinaryProviderTest extends UnitTestCase
{
    protected bool $backupEnvironment = true;
    private string|false $path = false;
    private string $projectPath = '';

    #[Before]
    protected function useEmptyProjectWithoutComposerInPath(): void
    {
        $this->path = getenv('PATH');
        putenv('PATH=/nonexistent');
        $this->projectPath = Environment::getVarPath() . '/tests/' . uniqid('project-');
        mkdir($this->projectPath, 0777, true);
        $this->testFilesToDelete[] = $this->projectPath;
        Environment::initialize(
            Environment::getContext(),
            true,
            true,
            $this->projectPath,
            $this->projectPath . '/public',
            Environment::getVarPath(),
            Environment::getConfigPath(),
            Environment::getCurrentScript(),
            'UNIX'
        );
    }

    #[After]
    protected function restorePath(): void
    {
        putenv('PATH=' . $this->path);
    }

    #[Test]
    public function missingComposerIsReportedAndNothingIsWritten(): void
    {
        $subject = new ComposerBinaryProvider(new EnglishLabels());

        self::assertFalse($subject->isAvailable());
        self::assertFalse($subject->isDownloaded());
        self::assertDirectoryDoesNotExist($this->projectPath . '/vendor');
        $this->expectException(ComposerNotFoundException::class);
        $subject->getPath();
    }

    #[Test]
    public function downloadedComposerIsUsed(): void
    {
        $subject = new ComposerBinaryProvider(new EnglishLabels());
        mkdir($this->projectPath . '/vendor/bin', 0777, true);
        file_put_contents($subject->getDownloadPath(), '<?php');

        self::assertSame($this->projectPath . '/vendor/bin/composer.phar', $subject->getPath());
        self::assertTrue($subject->isDownloaded());
    }

    #[Test]
    public function composerOfTheProjectWasNotDownloaded(): void
    {
        file_put_contents($this->projectPath . '/composer.phar', '<?php');

        self::assertFalse((new ComposerBinaryProvider(new EnglishLabels()))->isDownloaded());
    }

    #[Test]
    public function binDirMayBeRelativeOrAbsolute(): void
    {
        $subject = new ComposerBinaryProvider(new EnglishLabels());
        self::assertSame($this->projectPath . '/vendor/bin', $subject->getBinDir());

        file_put_contents($this->projectPath . '/composer.json', '{"config": {"bin-dir": "bin/"}}');
        self::assertSame($this->projectPath . '/bin', $subject->getBinDir());

        file_put_contents($this->projectPath . '/composer.json', '{"config": {"bin-dir": "/opt/bin"}}');
        self::assertSame('/opt/bin', $subject->getBinDir());
    }
}

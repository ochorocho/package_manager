<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\UpgradeProgress;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class UpgradeProgressTest extends UnitTestCase
{
    protected bool $backupEnvironment = true;

    private string $project;
    private UpgradeProgress $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = Environment::getVarPath() . '/tests/upgrade-' . bin2hex(random_bytes(4));
        mkdir($this->project . '/var', 0777, true);
        $this->testFilesToDelete[] = $this->project;
        file_put_contents($this->project . '/composer.json', 'old json');
        file_put_contents($this->project . '/composer.lock', 'old lock');
        Environment::initialize(
            Environment::getContext(),
            true,
            true,
            $this->project,
            $this->project . '/public',
            $this->project . '/var',
            $this->project . '/config',
            Environment::getCurrentScript(),
            'UNIX'
        );
        $binaryProvider = self::createStub(ComposerBinaryProvider::class);
        $binaryProvider->method('getBinDir')->willReturn($this->project . '/vendor/bin');
        $this->subject = new UpgradeProgress($binaryProvider);
    }

    #[Test]
    public function filesOfComposerAreRestored(): void
    {
        $this->subject->start('14.3.14');
        file_put_contents($this->project . '/composer.json', 'new json');
        file_put_contents($this->project . '/composer.lock', 'new lock');

        $this->subject->restoreFiles();

        self::assertStringEqualsFile($this->project . '/composer.json', 'old json');
        self::assertStringEqualsFile($this->project . '/composer.lock', 'old lock');
    }

    #[Test]
    public function lockFileOfAnEarlierUpgradeIsNotRestored(): void
    {
        $this->subject->start('13.4.0');
        unlink($this->project . '/composer.lock');
        $this->subject->start('14.3.14');

        $this->subject->restoreFiles();

        self::assertFileDoesNotExist($this->project . '/composer.lock');
    }

    #[Test]
    public function copiesAreKeptIfComposerWasInterrupted(): void
    {
        $this->subject->start('14.3.14');
        file_put_contents($this->project . '/composer.json', 'new json');

        try {
            $this->subject->start('14.3.14');
            self::fail('A second upgrade was started.');
        } catch (\RuntimeException $e) {
            self::assertSame(1798480003, $e->getCode());
        }

        self::assertStringEqualsFile($this->project . '/var/package_manager/before-upgrade/composer.json', 'old json');
    }

    #[Test]
    public function upgradeIsInterruptedUntilTheFilesAreRestored(): void
    {
        self::assertFalse($this->subject->isInterrupted('14.3.14'));

        $this->subject->start('14.3.14');
        file_put_contents($this->project . '/composer.lock', 'new lock');
        self::assertTrue($this->subject->isInterrupted('14.3.14'));
        self::assertFalse($this->subject->isInterrupted('15.0.0'));

        $this->subject->restoreFiles();
        self::assertFalse($this->subject->isInterrupted('14.3.14'));
    }

    #[Test]
    public function failedUpgradeCanBeRepeated(): void
    {
        $this->subject->start('14.3.14');
        $this->subject->fail();
        file_put_contents($this->project . '/composer.json', 'fixed json');

        $this->subject->start('14.3.14');

        self::assertStringEqualsFile($this->project . '/var/package_manager/before-upgrade/composer.json', 'fixed json');
    }

    #[Test]
    public function progressIsKeptUntilItIsCleared(): void
    {
        self::assertNull($this->subject->load());

        $this->subject->start('14.3.14');
        self::assertSame(['from' => '14.3.14', 'step' => 'composer', 'isFailed' => false], $this->subject->load());

        $this->subject->setStep(UpgradeProgress::STEP_SETUP);
        $this->subject->fail();
        self::assertSame(['from' => '14.3.14', 'step' => 'setup', 'isFailed' => true], $this->subject->load());

        $this->subject->setStep(UpgradeProgress::STEP_DONE);
        self::assertSame(['from' => '14.3.14', 'step' => 'done', 'isFailed' => false], $this->subject->load());

        $this->subject->clear();
        self::assertNull($this->subject->load());
    }

    #[Test]
    public function commandsWorkInTheProject(): void
    {
        $commands = $this->subject->getCommands();

        self::assertSame(["cd '" . $this->project . "'", 'vendor/bin/typo3 cache:flush', 'vendor/bin/typo3 extension:setup'], $commands['continue']);
        self::assertSame([
            "cd '" . $this->project . "'",
            "cp 'var/package_manager/before-upgrade/composer.json' composer.json",
            "cp 'var/package_manager/before-upgrade/composer.lock' composer.lock",
            'composer install',
            'vendor/bin/typo3 cache:flush',
        ], $commands['restore']);
    }
}

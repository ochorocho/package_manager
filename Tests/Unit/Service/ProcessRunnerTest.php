<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Dto\PhpBinary;
use Ochorocho\PackageManager\Exception\PhpBinaryException;
use Ochorocho\PackageManager\Service\ComposerBinaryLocator;
use Ochorocho\PackageManager\Service\PhpBinaryService;
use Ochorocho\PackageManager\Service\ProcessRunner;
use Ochorocho\PackageManager\Tests\Unit\TemporaryProjectTrait;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\ExecutableFinder;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ProcessRunnerTest extends UnitTestCase
{
    use TemporaryProjectTrait;

    protected bool $backupEnvironment = true;

    /**
     * Prints what the script received, with a shebang like the real scripts
     */
    private const SCRIPT = <<<'PHP'
        #!/usr/bin/env php
        <?php
        echo json_encode(['sapi' => PHP_SAPI, 'argv' => array_slice($argv, 1), 'cwd' => getcwd(), 'home' => getenv('COMPOSER_HOME')]);
        fwrite(fopen('php://stderr', 'w'), 'to stderr');
        exit(3);
        PHP;

    #[Test]
    public function composerRunsWithTheDetectedBinary(): void
    {
        $result = $this->createRunner(new PhpBinary(PHP_BINARY, PHP_VERSION))->runComposer(['show', 'a b'], 10);

        $data = json_decode($result->output, true);
        self::assertSame(['show', 'a b'], $data['argv']);
        self::assertSame(realpath($this->projectPath), $data['cwd']);
        self::assertSame(getenv('COMPOSER_HOME') ?: $this->projectPath . '/var/composer', $data['home']);
        self::assertSame('to stderr', $result->errorOutput);
        self::assertSame(3, $result->exitCode);
        self::assertFalse($result->success);
    }

    #[Test]
    public function typo3RunsWithTheDetectedBinary(): void
    {
        $this->createFile('vendor/bin/typo3', '<?php echo "typo3 " . $argv[1];');

        $result = $this->createRunner(new PhpBinary(PHP_BINARY, PHP_VERSION))->runTypo3(['cache:flush'], 10);

        self::assertSame('typo3 cache:flush', $result->output);
        self::assertTrue($result->success);
    }

    #[Test]
    public function cgiBinaryRunsThroughAWrapperThatIsRemovedAfterwards(): void
    {
        $phpCgi = (new ExecutableFinder())->find('php-cgi' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)
            ?? (new ExecutableFinder())->find('php-cgi');
        if ($phpCgi === null) {
            self::markTestSkipped('php-cgi is not installed');
        }
        $wrappers = glob(sys_get_temp_dir() . '/php-cgi-wrapper-*');

        $result = $this->createRunner(new PhpBinary($phpCgi, PHP_VERSION, true))->runComposer(['show', 'a b'], 10);

        $data = json_decode($result->output, true);
        self::assertSame('cgi-fcgi', $data['sapi']);
        self::assertSame(['show', 'a b'], $data['argv']);
        self::assertSame(3, $result->exitCode);
        self::assertSame($wrappers, glob(sys_get_temp_dir() . '/php-cgi-wrapper-*'));
    }

    #[Test]
    public function timeoutIsReportedAsFailedProcess(): void
    {
        $this->createFile('vendor/bin/typo3', '<?php echo "started"; sleep(20);');

        $result = $this->createRunner(new PhpBinary(PHP_BINARY, PHP_VERSION))->runTypo3([], 1);

        self::assertFalse($result->success);
        self::assertTrue($result->timedOut);
        self::assertStringContainsString('Stopped after 1 seconds', $result->errorOutput);
    }

    #[Test]
    public function missingPhpBinaryIsReportedAsFailedProcess(): void
    {
        $result = $this->createRunner(null)->runComposer(['show'], 10);

        self::assertFalse($result->success);
        self::assertStringContainsString('"phpBinary" setting', $result->errorOutput);
    }

    private function createRunner(?PhpBinary $php): ProcessRunner
    {
        $phpBinaryService = self::createStub(PhpBinaryService::class);
        if ($php === null) {
            $phpBinaryService->method('getBinary')->willThrowException(PhpBinaryException::notFound());
        } else {
            $phpBinaryService->method('getBinary')->willReturn($php);
        }
        $locator = self::createStub(ComposerBinaryLocator::class);
        $locator->method('locate')->willReturn($this->createFile('composer.phar', self::SCRIPT));
        $locator->method('getBinDir')->willReturn($this->projectPath . '/vendor/bin');

        return new ProcessRunner($phpBinaryService, $locator);
    }
}

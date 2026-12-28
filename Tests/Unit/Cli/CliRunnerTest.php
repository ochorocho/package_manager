<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Cli;

use Ochorocho\PackageManager\Cli\CliRunner;
use Ochorocho\PackageManager\Cli\PhpBinary;
use Ochorocho\PackageManager\Cli\PhpBinaryProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class CliRunnerTest extends UnitTestCase
{
    #[Test]
    public function scriptRunsWithTheProvidedBinaryAndArguments(): void
    {
        $script = $this->createFile('<?php echo PHP_BINARY, "|", implode(",", array_slice($argv, 1));');

        $result = $this->createSubject(new PhpBinary(PHP_BINARY, PHP_VERSION))->run($script, ['show', 'a b'], 10);

        self::assertTrue($result->success);
        self::assertSame(PHP_BINARY . '|show,a b', $result->output);
    }

    #[Test]
    public function severalRunsAreDoneAtTheSameTime(): void
    {
        // Each run waits for the file of the other one.
        $script = $this->createFile(<<<'PHP'
            <?php
            [, $own, $other] = $argv;
            file_put_contents($own, 'started');
            for ($i = 0; $i < 100 && file_get_contents($other) === ''; $i++) {
                usleep(50_000);
            }
            echo file_get_contents($other);
            PHP);
        [$first, $second] = [$this->createFile(''), $this->createFile('')];

        $results = $this->createSubject(new PhpBinary(PHP_BINARY, PHP_VERSION))
            ->runAll($script, ['a' => [$first, $second], 'b' => [$second, $first]], 10);

        self::assertSame(['a', 'b'], array_keys($results));
        self::assertSame('started', $results['a']->output);
        self::assertSame('started', $results['b']->output);
    }

    #[Test]
    public function failedScriptReturnsExitCodeAndErrorOutput(): void
    {
        $script = $this->createFile('<?php fwrite(STDERR, "broken"); exit(3);');

        $result = $this->createSubject(new PhpBinary(PHP_BINARY, PHP_VERSION))->run($script, [], 10);

        self::assertFalse($result->success);
        self::assertSame(3, $result->exitCode);
        self::assertSame('broken', $result->errorOutput);
    }

    #[Test]
    public function missingBinaryReturnsItsErrorWithoutRunningTheScript(): void
    {
        $marker = $this->createFile('');
        $script = $this->createFile(sprintf('<?php file_put_contents(%s, "ran");', var_export($marker, true)));

        $result = $this->createSubject(PhpBinary::unusable('No PHP'))->run($script, [], 10);

        self::assertFalse($result->success);
        self::assertSame('No PHP', $result->errorOutput);
        self::assertSame('', file_get_contents($marker));
    }

    #[Test]
    public function timeoutIsReportedAsFailure(): void
    {
        $script = $this->createFile('<?php sleep(10);');

        $result = $this->createSubject(new PhpBinary(PHP_BINARY, PHP_VERSION))->run($script, [], 1);

        self::assertFalse($result->success);
        self::assertStringContainsString('stopped after 1 seconds', $result->errorOutput);
    }

    #[Test]
    public function cgiBinaryReceivesArgumentsAndHeadersAreRemoved(): void
    {
        $cgiBinary = $this->createFile(sprintf(
            "#!/bin/sh\nprintf 'Content-type: text/html\\r\\n\\r\\n'\nexec %s \"\$@\"\n",
            escapeshellarg(PHP_BINARY)
        ));
        chmod($cgiBinary, 0755);
        $script = $this->createFile('<?php echo implode(",", array_slice($_SERVER["argv"], 1));');

        $result = $this->createSubject(new PhpBinary($cgiBinary, PHP_VERSION, isCgi: true))->run($script, ['show', '--direct'], 10);

        self::assertSame('show,--direct', $result->output);
    }

    #[Test]
    public function startedScriptOutlivesTheProcessThatStartedIt(): void
    {
        $marker = $this->createFile('');
        $log = $this->createFile('');
        $script = $this->createFile(sprintf(
            '<?php echo "out"; fwrite(STDERR, "err"); usleep(500000); file_put_contents(%s, $argv[1]);',
            var_export($marker, true)
        ));

        self::assertNull($this->createSubject(new PhpBinary(PHP_BINARY, PHP_VERSION))->start($script, ['a b'], $log));
        // The process object is gone here, which stops a normal process.
        self::assertSame('', file_get_contents($marker));

        for ($i = 0; $i < 50 && file_get_contents($marker) === ''; $i++) {
            usleep(100_000);
        }
        self::assertSame('a b', file_get_contents($marker));
        self::assertSame('outerr', file_get_contents($log));
    }

    #[Test]
    public function missingBinaryPreventsTheStart(): void
    {
        self::assertSame('No PHP', $this->createSubject(PhpBinary::unusable('No PHP'))->start('script.php', [], '/dev/null'));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function scriptContents(): iterable
    {
        yield 'PHP file' => ['<?php echo 1;', true];
        yield 'PHAR with shebang' => ["#!/usr/bin/env php\n<?php\nPhar::mapPhar();", true];
        yield 'shell wrapper' => ["#!/bin/sh\nexec php /opt/composer.phar \"\$@\"\n", false];
        yield 'empty file' => ['', false];
    }

    #[Test]
    #[DataProvider('scriptContents')]
    public function phpScriptsAreToldApartFromShellWrappers(string $content, bool $expected): void
    {
        self::assertSame($expected, CliRunner::isPhpScript($this->createFile($content)));
    }

    private function createSubject(PhpBinary $phpBinary): CliRunner
    {
        $provider = self::createStub(PhpBinaryProvider::class);
        $provider->method('get')->willReturn($phpBinary);
        return new CliRunner($provider);
    }

    private function createFile(string $content): string
    {
        $directory = Environment::getVarPath() . '/tests';
        GeneralUtility::mkdir_deep($directory);
        $path = (string)tempnam($directory, 'package-manager-');
        file_put_contents($path, $content);
        $this->testFilesToDelete[] = $path;
        return $path;
    }
}

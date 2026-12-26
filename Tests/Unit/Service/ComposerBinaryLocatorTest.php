<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Ochorocho\PackageManager\Service\ComposerBinaryLocator;
use Ochorocho\PackageManager\Tests\Unit\TemporaryProjectTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ComposerBinaryLocatorTest extends UnitTestCase
{
    use TemporaryProjectTrait;

    protected bool $backupEnvironment = true;

    /**
     * @return \Generator<string, array{string, bool}>
     */
    public static function composerInPath(): \Generator
    {
        yield 'PHAR' => ["#!/usr/bin/env php\n<?php\nPhar::mapPhar();", true];
        yield 'PHP script with fixed interpreter' => ["#!/usr/bin/php8.3\n<?php\n", true];
        yield 'PHP script without shebang' => ["<?php\n", true];
        yield 'shell wrapper' => ["#!/bin/sh\nexec php /opt/composer.phar \"$@\"\n", false];
        yield 'native binary' => ["\x7fELF\x02\x01<?php", false];
    }

    #[Test]
    #[DataProvider('composerInPath')]
    public function onlyPhpScriptsInPathAreUsed(string $content, bool $isUsed): void
    {
        $inPath = $this->createFile('bin/composer', $content);
        $inRoot = $this->createFile('composer.phar', "<?php\n");

        self::assertSame($isUsed ? $inPath : $inRoot, $this->createLocator($inPath)->locate());
    }

    #[Test]
    public function composerInBinDirIsUsed(): void
    {
        $this->createFile('composer.json', '{"config": {"bin-dir": "tools"}}');
        $inBinDir = $this->createFile('tools/composer.phar', "<?php\n");

        self::assertSame($inBinDir, $this->createLocator(null)->locate());
    }

    #[Test]
    public function failedDownloadIsAnError(): void
    {
        $this->expectException(ComposerNotFoundException::class);
        $this->createLocator(null)->locate();
    }

    #[Test]
    public function downloadedComposerIsStoredInTheBinDir(): void
    {
        $locator = $this->createLocator(null, $this->createResponse('<?php'), $this->createResponse(hash('sha256', '<?php') . '  composer.phar'));

        self::assertSame($this->projectPath . '/vendor/bin/composer.phar', $locator->locate());
        self::assertStringEqualsFile($this->projectPath . '/vendor/bin/composer.phar', '<?php');
    }

    /**
     * @return \Generator<string, array{string, int, string}>
     */
    public static function checksumProblems(): \Generator
    {
        yield 'wrong checksum' => [str_repeat('0', 64), 200, 'SHA-256 verification failed'];
        yield 'checksum not available' => ['', 404, 'HTTP 404'];
    }

    #[Test]
    #[DataProvider('checksumProblems')]
    public function downloadWithoutValidChecksumIsNotStored(string $checksum, int $status, string $expected): void
    {
        try {
            $this->createLocator(null, $this->createResponse('<?php'), $this->createResponse($checksum, $status))->locate();
            self::fail('The download was accepted');
        } catch (ComposerNotFoundException $e) {
            self::assertStringContainsString($expected, $e->getMessage());
            self::assertFileDoesNotExist($this->projectPath . '/vendor/bin/composer.phar');
        }
    }

    private function createResponse(string $body, int $status = 200): Response
    {
        $response = new Response('php://temp', $status);
        $response->getBody()->write($body);
        $response->getBody()->rewind();

        return $response;
    }

    private function createLocator(?string $composerInPath, Response ...$responses): ComposerBinaryLocator
    {
        $requestFactory = self::createStub(RequestFactory::class);
        $responses === []
            ? $requestFactory->method('request')->willThrowException(new \RuntimeException('No network in tests'))
            : $requestFactory->method('request')->willReturnOnConsecutiveCalls(...$responses);

        return new class ($requestFactory, $composerInPath) extends ComposerBinaryLocator {
            public function __construct(RequestFactory $requestFactory, private readonly ?string $composerInPath)
            {
                parent::__construct($requestFactory);
            }

            protected function findInPath(): ?string
            {
                return $this->composerInPath;
            }
        };
    }
}

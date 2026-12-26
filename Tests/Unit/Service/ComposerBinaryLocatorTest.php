<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Ochorocho\PackageManager\Service\ComposerBinaryLocator;
use Ochorocho\PackageManager\Tests\Unit\TemporaryProjectTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\RequestFactory;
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

    private function createLocator(?string $composerInPath): ComposerBinaryLocator
    {
        $requestFactory = self::createStub(RequestFactory::class);
        $requestFactory->method('request')->willThrowException(new \RuntimeException('No network in tests'));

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

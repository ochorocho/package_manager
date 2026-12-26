<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\File;

use Ochorocho\PackageManager\File\JsonFile;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class JsonFileTest extends UnitTestCase
{
    private string $directory = '';

    #[Before]
    protected function createDirectory(): void
    {
        $this->directory = Environment::getVarPath() . '/tests/' . uniqid('json-');
        mkdir($this->directory, 0777, true);
        $this->testFilesToDelete[] = $this->directory;
    }

    #[Test]
    public function onlyTheChangedValueDiffers(): void
    {
        $path = $this->directory . '/composer.json';
        file_put_contents($path, "{\n  \"require\": {},\n  \"url\": \"https://example.com/ä\",\n  \"list\": [\n    1.0\n  ],\n  \"a\": 1\n}\n");

        (new JsonFile($path))->change(static function (\stdClass $data): void {
            $data->a = 2;
        });

        self::assertSame(
            "{\n  \"require\": {},\n  \"url\": \"https://example.com/ä\",\n  \"list\": [\n    1.0\n  ],\n  \"a\": 2\n}\n",
            file_get_contents($path)
        );
    }

    #[Test]
    public function newFileIsOnlyReadableByItsOwner(): void
    {
        $path = $this->directory . '/auth.json';

        (new JsonFile($path))->change(static function (\stdClass $data): void {
            $data->a = 1;
        });

        self::assertSame(['a' => 1], (new JsonFile($path))->read());
        self::assertSame(0600, (int)fileperms($path) & 0777);
    }

    #[Test]
    public function modeIsKeptAndNoTemporaryFileIsLeft(): void
    {
        $path = $this->directory . '/composer.json';
        file_put_contents($path, '{}');
        chmod($path, 0664);

        (new JsonFile($path))->change(static function (\stdClass $data): void {
            $data->a = 1;
        });

        self::assertSame(0664, (int)fileperms($path) & 0777);
        self::assertSame(['.', '..', 'composer.json'], scandir($this->directory));
    }

    #[Test]
    public function linkedFileStaysALink(): void
    {
        file_put_contents($this->directory . '/target.json', '{}');
        symlink($this->directory . '/target.json', $this->directory . '/composer.json');

        (new JsonFile($this->directory . '/composer.json'))->change(static function (\stdClass $data): void {
            $data->a = 1;
        });

        self::assertTrue(is_link($this->directory . '/composer.json'));
        self::assertSame(['a' => 1], (new JsonFile($this->directory . '/target.json'))->read());
    }

    #[Test]
    public function invalidFileIsNotOverwritten(): void
    {
        $path = $this->directory . '/composer.json';
        file_put_contents($path, '{"a": ');

        try {
            (new JsonFile($path))->change(static function (\stdClass $data): void {});
            self::fail('An exception was expected');
        } catch (\RuntimeException $e) {
            self::assertSame(1798327023, $e->getCode());
        }
        self::assertSame('{"a": ', file_get_contents($path));
    }
}

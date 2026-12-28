<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Cli;

use Ochorocho\PackageManager\Cli\AnsiText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class AnsiTextTest extends UnitTestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function outputs(): iterable
    {
        yield 'colors stay' => ["\e[32ma/b\e[39m (\e[37;41m1.0\e[39;49m)\e[m", "\e[32ma/b\e[39m (\e[37;41m1.0\e[39;49m)\e[m"];
        yield 'only the last state of a progress bar' => ["one\n 0/2 [>---]\e[1G\e[2K 2/2 [====]\e[1G\e[2K\e[32mtwo\e[39m\n", "one\n\e[32mtwo\e[39m\n"];
        yield 'line written again' => ["10%\r20%\rdone\nnext", "done\nnext"];
        yield 'Windows line breaks' => ["one\r\ntwo\r\n", "one\ntwo\n"];
        yield 'cursor, screen and private modes' => ["\e[?25la\e[2Ab\e[Jc\e[?25h", 'abc'];
        yield 'window title and link' => ["\e]0;title\x07a\e]8;;https://example.org\e\\b\e]8;;\e\\", 'ab'];
        yield 'incomplete at the end' => ["a\e[3", 'a'];
        yield 'only the escape character' => ["a\e", 'a'];
        yield 'control characters except tab' => ["a\tb\x08\x00c", "a\tbc"];
        yield 'text in brackets' => ['[OK] <b>Done</b> [1m', '[OK] <b>Done</b> [1m'];
    }

    #[Test]
    #[DataProvider('outputs')]
    public function onlyTextAndColorsStay(string $output, string $expected): void
    {
        self::assertSame($expected, AnsiText::clean($output));
    }

    #[Test]
    public function colorsAreRemoved(): void
    {
        self::assertSame('a/b (1.0)', AnsiText::removeColors("\e[32ma/b\e[39m (\e[37;41m1.0\e[39;49m)\e[m"));
    }
}

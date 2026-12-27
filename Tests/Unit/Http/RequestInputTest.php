<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Http;

use Ochorocho\PackageManager\Http\RequestInput;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class RequestInputTest extends UnitTestCase
{
    #[Test]
    #[TestWith(['true', false, true])]
    #[TestWith(['ON', false, true])]
    #[TestWith([1, false, true])]
    #[TestWith([true, false, true])]
    #[TestWith(['false', true, false])]
    #[TestWith(['', true, false])]
    #[TestWith([0, true, false])]
    #[TestWith([null, true, true])]
    #[TestWith(['maybe', true, true])]
    #[TestWith([['1'], false, false])]
    public function booleansAreReadFromStrings(mixed $value, bool $default, bool $expected): void
    {
        self::assertSame($expected, RequestInput::fromBody(['key' => $value])->getBool('key', $default));
    }

    #[Test]
    public function onlyScalarValuesAreStrings(): void
    {
        $input = RequestInput::fromBody(['text' => ' a ', 'number' => 5, 'list' => ['a']]);

        self::assertSame('a', $input->getString('text'));
        self::assertSame('5', $input->getString('number'));
        self::assertSame('default', $input->getString('list', 'default'));
        self::assertSame('', $input->getString('missing'));
    }

    #[Test]
    public function listsHaveNoEmptyOrDoubleValues(): void
    {
        $input = RequestInput::fromBody(['packages' => ['x' => ' a/b ', 'a/b', '', ['c/d'], null, 'e/f'], 'text' => 'a/b']);

        self::assertSame(['a/b', 'e/f'], $input->getStringList('packages'));
        self::assertSame([], $input->getStringList('text'));
    }

    #[Test]
    public function bodyThatIsNoArrayIsEmpty(): void
    {
        self::assertSame('', RequestInput::fromBody('text')->getString('0'));
        self::assertSame('news', RequestInput::fromQuery((new ServerRequest())->withQueryParams(['q' => 'news']))->getString('q'));
    }
}

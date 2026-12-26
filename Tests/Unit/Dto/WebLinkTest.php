<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Dto;

use Ochorocho\PackageManager\Dto\WebLink;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class WebLinkTest extends UnitTestCase
{
    #[Test]
    #[TestWith(['https://example.com/a', 'https://example.com/a'])]
    #[TestWith(['HTTP://example.com', 'HTTP://example.com'])]
    #[TestWith(['javascript:alert(1)', ''])]
    #[TestWith(["\tjavascript:alert(1)//https://example.com", ''])]
    #[TestWith(['data:text/html,https://example.com', ''])]
    #[TestWith([null, ''])]
    #[TestWith([['https://example.com'], ''])]
    public function onlyWebAddressesAreKept(mixed $url, string $expected): void
    {
        self::assertSame($expected, WebLink::sanitize($url));
    }
}

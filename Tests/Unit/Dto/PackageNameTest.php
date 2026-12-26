<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Dto;

use Ochorocho\PackageManager\Dto\PackageName;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackageNameTest extends UnitTestCase
{
    #[Test]
    #[TestWith(['georgringer/news', true])]
    #[TestWith(['vendor.x/some_package--name', true])]
    #[TestWith(['', false])]
    #[TestWith(['news', false])]
    #[TestWith(['ext-gd', false])]
    #[TestWith(['typo3/*', false])]
    #[TestWith(['typo3/cms-cor?', false])]
    #[TestWith(['--working-dir=/tmp/a', false])]
    #[TestWith(['a/b c/d', false])]
    #[TestWith(['a/b:^1', false])]
    #[TestWith(["a/b\n", false])]
    #[TestWith(['a/../../b', false])]
    public function nameIsValidated(string $name, bool $expected): void
    {
        self::assertSame($expected, PackageName::isValid($name));
    }
}

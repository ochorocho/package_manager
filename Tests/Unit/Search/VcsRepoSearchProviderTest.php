<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Search;

use Ochorocho\PackageManager\Search\VcsRepoSearchProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class VcsRepoSearchProviderTest extends UnitTestCase
{
    #[Test]
    #[TestWith(['https://github.com/vendor/package.git'])]
    #[TestWith(['https://github.com/vendor/package'])]
    #[TestWith(['https://gitlab.example.com/group/vendor/package.git'])]
    #[TestWith(['git@github.com:vendor/package.git'])]
    #[TestWith(['ssh://git@example.com:2222/vendor/package.git'])]
    public function nameIsTakenFromTheUrl(string $url): void
    {
        self::assertSame('vendor/package', (new VcsRepoSearchProvider('test', $url))->search('PACK')[0]->name);
    }

    #[Test]
    #[TestWith(['https://github.com/vendor/package.git', 'other'])]
    #[TestWith(['https://example.com/package.git', 'package'])]
    public function otherRepositoriesAreNotFound(string $url, string $query): void
    {
        self::assertSame([], (new VcsRepoSearchProvider('test', $url))->search($query));
    }
}

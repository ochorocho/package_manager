<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Dto;

use Ochorocho\PackageManager\Dto\RepositoryRules;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class RepositoryRulesTest extends UnitTestCase
{
    #[Test]
    #[TestWith(['vcs', 'https://github.com/vendor/package.git'])]
    #[TestWith(['vcs', 'https://user@example.com:8443/vendor/package'])]
    #[TestWith(['vcs', 'ssh://git@example.com:2222/vendor/package.git'])]
    #[TestWith(['vcs', 'git@github.com:vendor/package.git'])]
    #[TestWith(['composer', 'https://repo.example.com'])]
    #[TestWith(['composer', 'https://repo.example.com/packages.json?a=b'])]
    #[TestWith(['path', 'packages/*'])]
    #[TestWith(['path', './packages/my..package'])]
    #[TestWith(['artifact', 'artifacts'])]
    public function urlIsAccepted(string $type, string $url): void
    {
        self::assertTrue(RepositoryRules::isValidUrl($type, $url));
    }

    #[Test]
    #[TestWith(['vcs', 'ext::sh -c id'])]
    #[TestWith(['vcs', 'http://example.com/vendor/package'])]
    #[TestWith(['vcs', 'file:///etc'])]
    #[TestWith(['vcs', '/srv/git/package'])]
    #[TestWith(['vcs', '--upload-pack=id'])]
    #[TestWith(['vcs', 'ssh://-oProxyCommand=id/a'])]
    #[TestWith(['vcs', 'ssh://git@-oProxyCommand=id/a'])]
    #[TestWith(['vcs', '-oProxyCommand=id@example.com:a'])]
    #[TestWith(['vcs', 'git@example.com:-a'])]
    #[TestWith(['vcs', "https://example.com/a\n"])]
    #[TestWith(['composer', 'http://repo.example.com'])]
    #[TestWith(['composer', 'ssh://git@example.com/a'])]
    #[TestWith(['composer', 'file:///etc'])]
    #[TestWith(['composer', 'https://'])]
    #[TestWith(['path', '../../'])]
    #[TestWith(['path', 'packages/../../other'])]
    #[TestWith(['path', 'packages\\..\\..\\other'])]
    #[TestWith(['path', '/etc/*'])]
    #[TestWith(['path', '~/packages'])]
    #[TestWith(['path', '$HOME/packages'])]
    #[TestWith(['path', 'C:\\packages'])]
    #[TestWith(['path', '-packages'])]
    #[TestWith(['artifact', '..'])]
    #[TestWith(['artifact', 'https://example.com'])]
    #[TestWith(['package', 'https://example.com'])]
    public function urlIsRejected(string $type, string $url): void
    {
        self::assertFalse(RepositoryRules::isValidUrl($type, $url));
    }

    #[Test]
    #[TestWith(['example.com', true])]
    #[TestWith(['localhost:8080', true])]
    #[TestWith(['', false])]
    #[TestWith(['https://example.com', false])]
    #[TestWith(['example.com/path', false])]
    #[TestWith(['user@example.com', false])]
    #[TestWith(['-example.com', false])]
    #[TestWith(["example.com\n", false])]
    #[TestWith(["\0example.com", false])]
    public function hostIsHostNameWithOptionalPort(string $host, bool $expected): void
    {
        self::assertSame($expected, RepositoryRules::isValidHost($host));
    }

    #[Test]
    #[TestWith(['my-Repo_1', true])]
    #[TestWith(['my.repo', false])]
    #[TestWith(['a b', false])]
    #[TestWith(["a\n", false])]
    public function nameContainsNoSpecialCharacters(string $name, bool $expected): void
    {
        self::assertSame($expected, RepositoryRules::isValidName($name));
    }
}

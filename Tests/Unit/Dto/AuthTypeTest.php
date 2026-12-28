<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Dto;

use Ochorocho\PackageManager\Dto\AuthType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class AuthTypeTest extends UnitTestCase
{
    /**
     * @return iterable<string, array{AuthType, mixed, array<string, string>}>
     */
    public static function httpHeaders(): iterable
    {
        yield 'http-basic' => [AuthType::HttpBasic, ['username' => 'a', 'password' => 'b'], ['Authorization' => 'Basic YTpi']];
        yield 'bearer' => [AuthType::Bearer, 'secret', ['Authorization' => 'Bearer secret']];
        yield 'github-oauth' => [AuthType::GithubOauth, 'secret', ['Authorization' => 'token secret']];
        yield 'gitlab-oauth' => [AuthType::GitlabOauth, 'secret', ['Authorization' => 'Bearer secret']];
        yield 'gitlab-token' => [AuthType::GitlabToken, 'secret', ['PRIVATE-TOKEN' => 'secret']];
        yield 'no credentials' => [AuthType::Bearer, null, []];
        yield 'forgejo-token' => [AuthType::ForgejoToken, ['username' => 'a', 'token' => 'secret'], ['Authorization' => 'token secret']];
        yield 'custom-headers' => [AuthType::CustomHeaders, ['X-Key: a:b', 'invalid', "X-Bad: a\nX-Other: b"], ['X-Key' => 'a:b']];
        yield 'type without support' => [AuthType::BitbucketOauth, ['consumer-key' => 'a', 'consumer-secret' => 'b'], []];
    }

    /**
     * @param array<string, string> $expected
     */
    #[Test]
    #[DataProvider('httpHeaders')]
    public function httpHeadersDependOnTheType(AuthType $type, mixed $entry, array $expected): void
    {
        self::assertSame($expected, $type->createHttpHeaders($entry));
    }

    #[Test]
    #[TestWith([AuthType::HttpBasic, ['username' => 'a', 'password' => 'b'], 'a:b'])]
    #[TestWith([AuthType::GithubOauth, 'secret', 'x-access-token:secret'])]
    #[TestWith([AuthType::GitlabOauth, 'secret', 'oauth2:secret'])]
    #[TestWith([AuthType::GitlabToken, 'secret', 'private-token:secret'])]
    #[TestWith([AuthType::ForgejoToken, ['username' => 'a', 'token' => 'secret'], 'a:secret'])]
    public function gitServersExpectAPassword(AuthType $type, mixed $entry, string $expected): void
    {
        self::assertSame(['Authorization' => 'Basic ' . base64_encode($expected)], $type->createGitHeaders($entry));
    }

    #[Test]
    public function headerWithLineBreakIsLeftOut(): void
    {
        $headers = [['name' => 'X-Key', 'value' => 'a'], ['name' => 'X-Bad', 'value' => "a\r\nX-Other: b"], ['name' => '', 'value' => 'c'], 'text'];

        self::assertSame(['X-Key: a'], AuthType::CustomHeaders->createEntry(['headers' => $headers]));
        self::assertNull(AuthType::CustomHeaders->createEntry([]));
    }

    #[Test]
    #[TestWith([['username' => 'a']])]
    #[TestWith([['username' => 'a', 'password' => '']])]
    #[TestWith([['username' => 'a', 'password' => ['b']]])]
    public function incompleteCredentialsHaveNoEntry(array $credentials): void
    {
        self::assertNull(AuthType::HttpBasic->createEntry($credentials));
    }

    /**
     * The form shows every field that is not marked in plain text.
     */
    #[Test]
    public function onlyNamesAreNotSecret(): void
    {
        $visible = [];
        foreach (AuthType::cases() as $type) {
            foreach ($type->toArray()['fields'] as ['key' => $key, 'isSecret' => $isSecret]) {
                $visible[$key] = !$isSecret;
            }
        }

        self::assertSame(['username', 'consumer-key'], array_keys(array_filter($visible)));
    }
}

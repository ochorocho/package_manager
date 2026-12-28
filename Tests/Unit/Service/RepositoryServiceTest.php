<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\File\JsonFile;
use Ochorocho\PackageManager\Service\ComposerRunner;
use Ochorocho\PackageManager\Service\RepositoryService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class RepositoryServiceTest extends UnitTestCase
{
    protected bool $backupEnvironment = true;
    private string $projectPath = '';

    #[Before]
    protected function useOwnProject(): void
    {
        $this->projectPath = Environment::getVarPath() . '/tests/' . uniqid('project-');
        mkdir($this->projectPath, 0777, true);
        $this->testFilesToDelete[] = $this->projectPath;
        Environment::initialize(
            Environment::getContext(),
            true,
            true,
            $this->projectPath,
            $this->projectPath . '/public',
            Environment::getVarPath(),
            Environment::getConfigPath(),
            Environment::getCurrentScript(),
            'UNIX'
        );
    }

    #[Test]
    public function repositoriesOfBothNotationsAreListed(): void
    {
        $this->writeComposerJson([
            'keyed' => ['type' => 'vcs', 'url' => 'https://example.com/a.git'],
            'packagist.org' => false,
            0 => ['name' => 'listed', 'type' => 'path', 'url' => 'packages/*', 'canonical' => false, 'only' => ['a/*']],
            1 => ['packagist.org' => false],
        ]);

        self::assertSame([
            ['name' => 'keyed', 'label' => 'keyed', 'type' => 'vcs', 'url' => 'https://example.com/a.git', 'canonical' => true, 'only' => [], 'exclude' => []],
            ['name' => 'listed', 'label' => 'listed', 'type' => 'path', 'url' => 'packages/*', 'canonical' => false, 'only' => ['a/*'], 'exclude' => []],
        ], $this->createSubject()->listRepositories());
    }

    #[Test]
    public function repositoriesWithoutNameAreShownWithTheirAddress(): void
    {
        $this->writeComposerJson([
            ['type' => 'path', 'url' => '../'],
            ['type' => 'composer', 'url' => 'https://user:secret@example.com/satis'],
            ['type' => 'vcs', 'url' => 'git@example.com:a/b.git'],
            ['type' => 'package', 'package' => []],
            ['name' => '4', 'type' => 'path', 'url' => 'packages/*'],
        ]);

        $repositories = $this->createSubject()->listRepositories();

        self::assertSame(['../', 'example.com/satis', 'git@example.com:a/b.git', 'package', '4'], array_column($repositories, 'label'));
        self::assertSame(['0', '1', '2', '3', '4'], array_column($repositories, 'name'));
    }

    /**
     * @return array<string, array{array<int|string, mixed>, bool}>
     */
    public static function packagistSettings(): array
    {
        $mirror = ['type' => 'composer', 'url' => 'https://mirror.example.com'];
        $packagist = ['type' => 'composer', 'url' => 'https://repo.packagist.org'];

        return [
            'default' => [[], true],
            'other repository' => [['mirror' => $mirror], true],
            'disabled by key' => [['packagist.org' => false], false],
            'disabled by old key' => [['packagist' => false], false],
            'disabled in a list' => [[$mirror, ['packagist.org' => false]], false],
            'replaced by key' => [['packagist.org' => $mirror], false],
            'replaced in a list' => [[['name' => 'packagist.org', ...$mirror]], false],
            'added again' => [['packagist.org' => false, 'public' => $packagist], true],
        ];
    }

    /**
     * @param array<int|string, mixed> $repositories
     */
    #[Test]
    #[DataProvider('packagistSettings')]
    public function packagistCanBeDisabled(array $repositories, bool $expected): void
    {
        $this->writeComposerJson($repositories);

        self::assertSame($expected, $this->createSubject()->isPackagistEnabled());
    }

    #[Test]
    public function listedRepositoryIsRemovedWhenComposerCanNotDoIt(): void
    {
        $this->writeComposerJson([
            ['name' => 'remove-me', 'type' => 'vcs', 'url' => 'https://example.com/a.git'],
            ['name' => 'keep-me', 'type' => 'path', 'url' => 'packages/*'],
        ]);

        self::assertTrue($this->createSubject()->removeRepository('remove-me')->success);
        self::assertSame(
            ['name' => 'root/project', 'repositories' => [['name' => 'keep-me', 'type' => 'path', 'url' => 'packages/*']]],
            json_decode((string)file_get_contents($this->projectPath . '/composer.json'), true)
        );
    }

    #[Test]
    public function unknownRepositoryLeavesComposerJsonUntouched(): void
    {
        $this->writeComposerJson([['name' => 'keep-me', 'type' => 'path', 'url' => 'packages/*']]);
        $before = file_get_contents($this->projectPath . '/composer.json');

        self::assertFalse($this->createSubject()->removeRepository('unknown')->success);
        self::assertSame($before, file_get_contents($this->projectPath . '/composer.json'));
    }

    #[Test]
    public function emptyObjectsStayObjectsWhenARepositoryIsRemoved(): void
    {
        file_put_contents(
            $this->projectPath . '/composer.json',
            '{"require": {}, "config": {}, "extra": {"empty": {}}, "repositories": {"remove-me": {"type": "vcs", "url": "https://example.com/a.git"}}}'
        );

        self::assertTrue($this->createSubject()->removeRepository('remove-me')->success);
        self::assertSame(
            '{"require":{},"config":{},"extra":{"empty":{}},"repositories":{}}',
            json_encode(json_decode((string)file_get_contents($this->projectPath . '/composer.json')))
        );
    }

    #[Test]
    public function repositoryWithoutNameIsRemovedByItsPosition(): void
    {
        $this->writeComposerJson([
            ['type' => 'vcs', 'url' => 'https://example.com/a.git'],
            ['type' => 'vcs', 'url' => 'https://example.com/b.git'],
        ]);

        // Composer 2.11 reports success here without a change.
        self::assertTrue($this->createSubject(new CliResult(true, '', '', 0))->removeRepository('1')->success);
        self::assertSame(['https://example.com/a.git'], array_column($this->createSubject()->listRepositories(), 'url'));
    }

    #[Test]
    public function unknownRepositoryNeverReachesComposer(): void
    {
        $this->writeComposerJson([]);
        $composer = $this->createMock(ComposerRunner::class);
        $composer->expects(self::never())->method('run');

        $result = (new RepositoryService($composer, new EnglishLabels()))->removeRepository('unknown');

        self::assertFalse($result->success);
        self::assertStringContainsString('unknown', $result->errorOutput);
    }

    /**
     * @return array<string, array{string, array<string, mixed>, mixed}>
     */
    public static function credentialsOfAllTypes(): array
    {
        return [
            'http-basic' => ['http-basic', ['username' => 'user', 'password' => '--p"w'], ['username' => 'user', 'password' => '--p"w']],
            'bearer' => ['bearer', ['token' => 'secret'], 'secret'],
            'github-oauth' => ['github-oauth', ['token' => 'secret'], 'secret'],
            'gitlab-token' => ['gitlab-token', ['token' => 'secret'], 'secret'],
            'gitlab-oauth' => ['gitlab-oauth', ['token' => 'secret'], 'secret'],
            'bitbucket-oauth' => [
                'bitbucket-oauth',
                ['consumer-key' => 'key', 'consumer-secret' => 'secret'],
                ['consumer-key' => 'key', 'consumer-secret' => 'secret'],
            ],
            'forgejo-token' => ['forgejo-token', ['username' => 'user', 'token' => 'secret'], ['username' => 'user', 'token' => 'secret']],
            'custom-headers' => ['custom-headers', ['headers' => [['name' => ' API-TOKEN ', 'value' => 'secret'], ['name' => '', 'value' => '']]], ['API-TOKEN: secret']],
        ];
    }

    /**
     * @param array<string, mixed> $credentials
     */
    #[Test]
    #[DataProvider('credentialsOfAllTypes')]
    public function credentialsAreStoredAsComposerDoesWithoutRunningIt(string $type, array $credentials, mixed $expected): void
    {
        $composer = $this->createMock(ComposerRunner::class);
        $composer->expects(self::never())->method(self::anything());
        $subject = new RepositoryService($composer, new EnglishLabels());

        self::assertTrue($subject->setAuth($type, 'example.com:8080', $credentials)->success);
        self::assertSame([$type => ['example.com:8080' => $expected]], JsonFile::inProject('auth.json')->read());

        self::assertTrue($subject->removeAuth($type, 'example.com:8080')->success);
        self::assertSame([], $subject->listAuth());
    }

    #[Test]
    public function otherCredentialsAreKept(): void
    {
        file_put_contents($this->projectPath . '/auth.json', '{"bearer": {"a.example.com": "one"}, "http-basic": {}}');
        $subject = $this->createSubject();

        $subject->setAuth('bearer', 'b.example.com', ['token' => 'two']);
        $subject->removeAuth('bearer', 'a.example.com');

        self::assertSame(
            '{"bearer":{"b.example.com":"two"},"http-basic":{}}',
            json_encode(json_decode((string)file_get_contents($this->projectPath . '/auth.json')))
        );
    }

    #[Test]
    public function incompleteOrUnknownCredentialsAreNotStored(): void
    {
        $subject = $this->createSubject();

        self::assertFalse($subject->setAuth('http-basic', 'example.com', ['username' => 'user'])->success);
        self::assertFalse($subject->setAuth('custom-headers', 'example.com', ['headers' => [['name' => 'A', 'value' => "b\r\nC: d"]]])->success);
        self::assertFalse($subject->setAuth('unknown', 'example.com', ['token' => 'secret'])->success);
        self::assertFalse($subject->removeAuth('bearer', 'example.com')->success);
        self::assertFileDoesNotExist($this->projectPath . '/auth.json');
    }

    #[Test]
    #[TestWith(['https://example.com/packages.json', ['PRIVATE-TOKEN' => 'secret']])]
    #[TestWith(['https://EXAMPLE.com/packages.json', ['PRIVATE-TOKEN' => 'secret']])]
    #[TestWith(['http://example.com/packages.json', []])]
    #[TestWith(['https://sub.example.com/packages.json', []])]
    #[TestWith(['https://example.com:8443/packages.json', []])]
    #[TestWith(['https://example.com@other.example.org/packages.json', []])]
    #[TestWith(['not a url', []])]
    public function credentialsAreOnlyUsedForTheirHost(string $url, array $expected): void
    {
        $subject = $this->createSubject();
        $subject->setAuth('gitlab-token', 'example.com', ['token' => 'secret']);

        self::assertSame($expected, $subject->getAuthHeadersForUrl($url));
    }

    /**
     * @param array<int|string, mixed> $repositories
     */
    private function writeComposerJson(array $repositories): void
    {
        file_put_contents(
            $this->projectPath . '/composer.json',
            json_encode(['name' => 'root/project', 'repositories' => $repositories], JSON_THROW_ON_ERROR)
        );
    }

    private function createSubject(?CliResult $result = null): RepositoryService
    {
        $composer = self::createStub(ComposerRunner::class);
        $composer->method('run')->willReturn($result ?? new CliResult(false, '', 'Not found', 1));

        return new RepositoryService($composer, new EnglishLabels());
    }
}

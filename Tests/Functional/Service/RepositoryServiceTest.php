<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Functional\Service;

use Ochorocho\PackageManager\Service\RepositoryService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Runs the real Composer in the test instance
 */
final class RepositoryServiceTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['ochorocho/package-manager'];
    protected bool $initializeDatabase = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->removeProjectFiles();
    }

    protected function tearDown(): void
    {
        $this->removeProjectFiles();
        parent::tearDown();
    }

    #[Test]
    public function addedRepositoryIsListedAndCanBeRemoved(): void
    {
        $this->writeComposerJson('{"require": {}}');
        $subject = $this->get(RepositoryService::class);

        $result = $subject->addRepository('satis', 'composer', 'https://example.com');

        self::assertTrue($result->success, $result->errorOutput);
        self::assertSame([['name' => 'satis', 'type' => 'composer', 'url' => 'https://example.com']], $subject->listRepositories());

        $result = $subject->removeRepository('satis');

        self::assertTrue($result->success, $result->errorOutput);
        self::assertSame([], $subject->listRepositories());
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function repositories(): \Generator
    {
        yield 'keyed' => ['{"a": {"type": "vcs", "url": "https://a"}, "b": {"type": "vcs", "url": "https://b"}}', 'a'];
        yield 'list with names' => ['[{"name": "a", "type": "vcs", "url": "https://a"}, {"type": "vcs", "url": "https://b"}]', 'a'];
        yield 'list without names' => ['[{"type": "vcs", "url": "https://a"}, {"type": "vcs", "url": "https://b"}]', '0'];
    }

    #[Test]
    #[DataProvider('repositories')]
    public function onlyTheSelectedRepositoryIsRemovedAndEmptyObjectsAreKept(string $repositories, string $name): void
    {
        $this->writeComposerJson('{"config": {}, "extra": {"empty": {}}, "repositories": ' . $repositories . '}');
        $subject = $this->get(RepositoryService::class);

        $result = $subject->removeRepository($name);

        self::assertTrue($result->success, $result->errorOutput);
        self::assertSame(['https://b'], array_column($subject->listRepositories(), 'url'));
        self::assertMatchesRegularExpression('/"empty": \{\s*\}/', (string)file_get_contents(Environment::getProjectPath() . '/composer.json'));
    }

    #[Test]
    public function unknownRepositoryIsAnErrorOrChangesNothing(): void
    {
        $this->writeComposerJson('{"repositories": [{"type": "vcs", "url": "https://a"}]}');
        $subject = $this->get(RepositoryService::class);

        $subject->removeRepository('missing');

        self::assertCount(1, $subject->listRepositories());
    }

    #[Test]
    public function credentialsAreStoredButNeverListed(): void
    {
        $this->writeComposerJson('{}');
        $subject = $this->get(RepositoryService::class);

        $result = $subject->setAuth('http-basic', 'example.com', ['username' => 'user', 'password' => 's3cret']);

        self::assertTrue($result->success, $result->errorOutput);
        self::assertStringNotContainsString('s3cret', $result->command);
        self::assertSame([['host' => 'example.com', 'type' => 'HTTP Basic']], $subject->listAuth());
        self::assertSame(['Authorization' => 'Basic ' . base64_encode('user:s3cret')], $subject->getAuthHeadersForUrl('https://example.com/p'));

        self::assertTrue($subject->removeAuth('HTTP Basic', 'example.com')->success);
        self::assertSame([], $subject->listAuth());
    }

    private function writeComposerJson(string $content): void
    {
        file_put_contents(Environment::getProjectPath() . '/composer.json', $content);
    }

    private function removeProjectFiles(): void
    {
        foreach (['composer.json', 'auth.json'] as $file) {
            @unlink(Environment::getProjectPath() . '/' . $file);
        }
    }
}

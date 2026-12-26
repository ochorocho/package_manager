<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\RepositoryService;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\Test;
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
            0 => ['name' => 'listed', 'type' => 'path', 'url' => 'packages/*'],
        ]);

        self::assertSame([
            ['name' => 'keyed', 'type' => 'vcs', 'url' => 'https://example.com/a.git'],
            ['name' => 'listed', 'type' => 'path', 'url' => 'packages/*'],
        ], $this->createSubject()->listRepositories());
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
    public function successOfComposerWithoutAChangeIsAnError(): void
    {
        $this->writeComposerJson([]);

        $result = $this->createSubject(new CliResult(true, '', '', 0))->removeRepository('unknown');

        self::assertFalse($result->success);
        self::assertStringContainsString('unknown', $result->errorOutput);
    }

    #[Test]
    public function credentialsAreNoOptionsAndNotPartOfTheCommandShown(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->expects(self::once())->method('runComposer')
            ->with(['config', '--no-interaction', '--no-ansi', '--', 'http-basic.example.com', 'user', '--secret'])
            ->willReturn(new CliResult(true, '', '', 0));

        $result = (new RepositoryService($composerService, new EnglishLabels()))
            ->setAuth('http-basic', 'example.com', ['username' => 'user', 'password' => '--secret']);

        self::assertStringNotContainsString('secret', $result->command);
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
        $composerService = self::createStub(ComposerService::class);
        $composerService->method('runComposer')->willReturn($result ?? new CliResult(false, '', 'Not found', 1));

        return new RepositoryService($composerService, new EnglishLabels());
    }
}

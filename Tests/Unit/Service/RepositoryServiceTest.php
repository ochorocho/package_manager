<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\RepositoryService;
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
    public function credentialsAreNoOptionsAndNotPartOfTheCommandShown(): void
    {
        $composerService = $this->createMock(ComposerService::class);
        $composerService->expects(self::once())->method('runComposer')
            ->with(['config', '--no-interaction', '--no-ansi', '--', 'http-basic.example.com', 'user', '--secret'])
            ->willReturn(new CliResult(true, '', '', 0));

        $result = (new RepositoryService($composerService))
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

    private function createSubject(): RepositoryService
    {
        $composerService = self::createStub(ComposerService::class);
        $composerService->method('runComposer')->willReturn(new CliResult(false, '', 'Not found', 1));

        return new RepositoryService($composerService);
    }
}

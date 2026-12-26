<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Cli\CliRunner;
use Ochorocho\PackageManager\Dto\UpdateOptions;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\ComposerService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ComposerServiceTest extends UnitTestCase
{
    protected bool $backupEnvironment = true;

    #[Test]
    public function failedUpdateCheckIsReportedAndNotCached(): void
    {
        $cache = $this->createMock(FrontendInterface::class);
        $cache->method('get')->willReturn(false);
        $cache->expects(self::never())->method('set');

        $this->expectException(ComposerCommandFailedException::class);
        $this->expectExceptionMessage('No network');

        $this->createSubject(new CliResult(false, '', 'No network', 1), $cache)->getOutdatedPackagesCached();
    }

    #[Test]
    public function outdatedPackagesAreCached(): void
    {
        $cache = $this->createMock(FrontendInterface::class);
        $cache->method('get')->willReturn(false);
        $cache->expects(self::once())->method('set');
        $json = '{"installed":[{"name":"a/b","version":"1.0","latest":"1.1","latest-status":"semver-safe-update"}]}';

        self::assertSame(
            ['a/b' => ['current' => '1.0', 'latest' => '1.1', 'latestStatus' => 'semver-safe-update']],
            $this->createSubject(new CliResult(true, $json, '', 0), $cache)->getOutdatedPackagesCached()
        );
    }

    #[Test]
    public function packagesWithoutMatchingVersionAreNotOutdated(): void
    {
        $json = '{"installed":[{"name":"a/b","version":"dev-main","latest":"[none matched]","latest-status":"update-possible"}]}';

        self::assertSame([], $this->createSubject(new CliResult(true, $json, '', 0))->getOutdatedPackages());
    }

    /**
     * Exit codes of the audit: 1 for advisories, 2 for abandoned packages, 3 for both.
     */
    #[Test]
    public function auditFindingsAreNoFailure(): void
    {
        $json = json_encode([
            'advisories' => ['a/b' => [['title' => 'XSS', 'cve' => null, 'severity' => 'high', 'affectedVersions' => '<2', 'link' => 'javascript:alert(1)']]],
            'abandoned' => ['c/d' => 'e/f', 'g/h' => null],
        ], JSON_THROW_ON_ERROR);

        self::assertSame(
            [
                'advisories' => [['package' => 'a/b', 'title' => 'XSS', 'cve' => '', 'severity' => 'high', 'affectedVersions' => '<2', 'link' => '']],
                'abandoned' => ['c/d' => 'e/f', 'g/h' => ''],
            ],
            $this->createSubject(new CliResult(false, $json, '', 3))->getAudit()
        );
    }

    #[Test]
    public function auditWithoutResultIsAFailure(): void
    {
        $this->expectException(ComposerCommandFailedException::class);

        $this->createSubject(new CliResult(false, '', 'No network', 100))->getAudit();
    }

    /**
     * @return iterable<string, array{list<string>, UpdateOptions, string}>
     */
    public static function updateCommands(): iterable
    {
        yield 'all' => [[], new UpdateOptions(), 'composer update'];
        yield 'all, patches only' => [[], new UpdateOptions(patchOnly: true), 'composer update --patch-only'];
        yield 'all, minimal changes would update nothing' => [[], new UpdateOptions(minimalChanges: true), 'composer update'];
        yield 'selected' => [['a/b', 'c/d'], new UpdateOptions(true, true), 'composer update a/b c/d --with-all-dependencies --minimal-changes --patch-only'];
    }

    /**
     * @param list<string> $packages
     */
    #[Test]
    #[DataProvider('updateCommands')]
    public function updateOptionsArePassedToComposer(array $packages, UpdateOptions $options, string $expected): void
    {
        $command = $this->createSubject(new CliResult(true, '', '', 0))->updatePackages($packages, true, $options)->command;

        self::assertSame($expected . ' --no-interaction --no-ansi --dry-run', $command);
    }

    #[Test]
    public function versionChangeMayUpdateDependencies(): void
    {
        $command = $this->createSubject(new CliResult(true, '', '', 0))->requirePackages(['a/b:^2.0'])->command;

        self::assertStringStartsWith('composer require a/b:^2.0 --with-all-dependencies', $command);
    }

    #[Test]
    public function failedDependencyTreeIsNotEmptyTree(): void
    {
        $this->expectException(ComposerCommandFailedException::class);

        $this->createSubject(new CliResult(false, '', 'Broken', 1))->getDependencyTree();
    }

    #[Test]
    #[TestWith([0, '', true])]
    #[TestWith([2, 'name : The property name is required', true])]
    #[TestWith([2, "# Lock file errors\n- The lock file is not up to date with the latest changes in composer.json", false])]
    #[TestWith([1, 'The command was stopped after 120 seconds.', false])]
    public function onlyLockFileProblemsMakeTheLockFileOutdated(int $exitCode, string $errorOutput, bool $expected): void
    {
        $projectPath = Environment::getVarPath() . '/tests/project';
        @mkdir($projectPath, 0777, true);
        touch($projectPath . '/composer.lock');
        $this->testFilesToDelete[] = $projectPath;
        Environment::initialize(
            Environment::getContext(),
            true,
            true,
            $projectPath,
            $projectPath . '/public',
            Environment::getVarPath(),
            Environment::getConfigPath(),
            Environment::getCurrentScript(),
            'UNIX'
        );

        $diagnostics = $this->createSubject(new CliResult($exitCode === 0, '', $errorOutput, $exitCode))->getComposerDiagnostics();

        self::assertSame($expected, $diagnostics['lockFresh']);
    }

    private function createSubject(CliResult $result, ?FrontendInterface $cache = null): ComposerService
    {
        $runner = self::createStub(CliRunner::class);
        $runner->method('run')->willReturn($result);

        return new ComposerService(
            $cache ?? self::createStub(FrontendInterface::class),
            $runner,
            self::createStub(ComposerBinaryProvider::class)
        );
    }
}

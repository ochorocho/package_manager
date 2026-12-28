<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Cli\CliRunner;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\ComposerRunner;
use Ochorocho\PackageManager\Service\ComposerService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ComposerServiceTest extends UnitTestCase
{
    protected bool $backupEnvironment = true;

    /**
     * @return iterable<string, array{list<string>, OperationOptions, string}>
     */
    public static function updateCommands(): iterable
    {
        yield 'all' => [[], new OperationOptions(), 'composer update'];
        yield 'all, patches only' => [[], new OperationOptions(patchOnly: true), 'composer update --patch-only'];
        yield 'all, minimal changes would update nothing' => [[], new OperationOptions(minimalChanges: true), 'composer update'];
        yield 'selected' => [['a/b', 'c/d'], new OperationOptions(true, true), 'composer update a/b c/d --with-all-dependencies --minimal-changes --patch-only'];
    }

    /**
     * @param list<string> $packages
     */
    #[Test]
    #[DataProvider('updateCommands')]
    public function optionsArePassedToComposer(array $packages, OperationOptions $options, string $expected): void
    {
        $command = $this->createSubject(new CliResult(true, '', '', 0))->updatePackages($packages, true, $options)->command;

        self::assertSame($expected . ' --no-interaction --dry-run', $command);
    }

    #[Test]
    public function versionChangeMayUpdateDependencies(): void
    {
        $command = $this->createSubject(new CliResult(true, '', '', 0))->requirePackages(['a/b:^2.0'])->command;

        self::assertStringStartsWith('composer require a/b:^2.0 --with-all-dependencies', $command);
    }

    /**
     * Exit code 1 of the dry run: there are versions to raise, or it failed.
     */
    #[Test]
    #[TestWith([1, "./composer.json would be updated with:\n - require.a/b: ^1.2", true])]
    #[TestWith([0, 'No requirements to update in ./composer.json.', true])]
    #[TestWith([1, './composer.json is not readable.', false])]
    #[TestWith([2, 'The lock file is not up to date', false])]
    public function versionsToRaiseAreNoFailure(int $exitCode, string $output, bool $expected): void
    {
        self::assertSame($expected, $this->createSubject(new CliResult($exitCode === 0, $output, '', $exitCode))->bumpRequirements()->success);
    }

    #[Test]
    public function changedFilesAreListedByPackage(): void
    {
        $output = <<<'OUT'
            /project/vendor/a/b:
                ./Classes/A.php
                ./Classes/B.php
            /project/vendor/c/d:
                M src/C.php
            /project/vendor/e/f:
                From 1.0.0 to dev-main
            OUT;

        self::assertSame(
            ['a/b' => ['./Classes/A.php', './Classes/B.php'], 'c/d' => ['M src/C.php']],
            $this->createSubject(new CliResult(false, $output, 'You have changes', 5))->getLocalChanges()
        );
    }

    #[Test]
    public function linkedPackagesAreNotOverwritten(): void
    {
        $this->createProject(['source/A.php' => '', 'vendor/a/b/B.php' => '']);
        $vendor = Environment::getProjectPath() . '/vendor/a';
        symlink(Environment::getProjectPath() . '/source', $vendor . '/linked');
        $output = $vendor . "/linked:\n    ./A.php\n" . $vendor . "/b:\n    ./B.php\n";

        self::assertSame(['a/b' => ['./B.php']], $this->createSubject(new CliResult(false, $output, '', 1))->getLocalChanges());
    }

    #[Test]
    public function failedStatusIsNotReportedAsUnchanged(): void
    {
        self::assertSame([], $this->createSubject(new CliResult(true, '', 'No local changes', 0))->getLocalChanges());
        self::assertNull($this->createSubject(new CliResult(false, '', 'Broken', 1))->getLocalChanges());
        self::assertNull($this->createSubject(new CliResult(false, 'Fatal error', '', 255))->getLocalChanges());
    }

    /**
     * @return iterable<string, array{'requirePackages'|'removePackages', list<string>, OperationOptions, string}>
     */
    public static function developmentCommands(): iterable
    {
        $none = new OperationOptions();
        yield 'other version stays in require-dev' => ['requirePackages', ['Dev/tool:^2'], $none, 'require Dev/tool:^2 --dev --with-all-dependencies'];
        yield 'new package' => ['requirePackages', ['a/new'], $none, 'require a/new'];
        yield 'new package for development' => ['requirePackages', ['a/new'], new OperationOptions(dev: true), 'require a/new --dev'];
        yield 'remove from require-dev' => ['removePackages', ['dev/tool'], $none, 'remove dev/tool --dev'];
        yield 'remove from require' => ['removePackages', ['a/b'], $none, 'remove a/b'];
    }

    /**
     * @param list<string> $packages
     */
    #[Test]
    #[DataProvider('developmentCommands')]
    public function developmentPackagesUseTheirSection(string $method, array $packages, OperationOptions $options, string $expected): void
    {
        $this->createProject(['composer.json' => '{"require":{"a/b":"^1"},"require-dev":{"dev/tool":"^1"}}']);
        $subject = $this->createSubject(new CliResult(true, '', '', 0));

        $result = $method === 'requirePackages'
            ? $subject->requirePackages($packages, true, $options)
            : $subject->removePackages($packages, true);

        self::assertSame('composer ' . $expected . ' --no-interaction --dry-run', $result->command);
    }

    /**
     * @return iterable<string, array{list<string>, bool, string}>
     */
    public static function upgrades(): iterable
    {
        $packages = ['typo3/cms-core:^15.0', 'a/b', 'dev/tool:^2'];
        yield 'one section' => [['typo3/cms-core:^15.0', 'a/b'], false, 'composer require typo3/cms-core:^15.0 a/b --with-all-dependencies --no-interaction'];
        yield 'both sections' => [
            $packages,
            false,
            'composer require --no-update typo3/cms-core:^15.0 --no-interaction'
                . ' && composer require --dev --no-update dev/tool:^2 --no-interaction'
                . ' && composer update typo3/cms-core a/b dev/tool --with-all-dependencies --no-interaction',
        ];
        // "--no-update" would write composer.json even in a dry run.
        yield 'preview' => [$packages, true, 'composer require typo3/cms-core:^15.0 a/b dev/tool:^2 --with-all-dependencies --no-interaction --dry-run'];
    }

    /**
     * @param list<string> $packages
     */
    #[Test]
    #[DataProvider('upgrades')]
    public function upgradeKeepsPackagesInTheirSection(array $packages, bool $dryRun, string $expected): void
    {
        $this->createProject(['composer.json' => '{"require":{"typo3/cms-core":"^14","a/b":"^1"},"require-dev":{"dev/tool":"^1"}}']);

        self::assertSame($expected, $this->createSubject(new CliResult(true, '', '', 0))->upgradePackages($packages, $dryRun)->command);
    }

    #[Test]
    public function upgradeStopsAtTheFirstCommandThatFails(): void
    {
        $this->createProject(['composer.json' => '{"require":{"a/b":"^1"},"require-dev":{"dev/tool":"^1"}}']);

        $result = $this->createSubject(new CliResult(false, '', 'Broken', 2))->upgradePackages(['a/b:^2', 'dev/tool:^2'], false);

        self::assertSame([false, 2, 'Broken'], [$result->success, $result->exitCode, $result->errorOutput]);
        self::assertSame('composer require --no-update a/b:^2 --no-interaction', $result->command);
    }

    #[Test]
    public function projectWithoutDevelopmentPackagesStaysWithoutThem(): void
    {
        $this->createProject(['vendor/composer/installed.json' => '{"packages":[],"dev":false}']);
        $subject = $this->createSubject(new CliResult(true, '', '', 0));

        self::assertSame(
            [
                'composer install --no-dev --no-interaction --dry-run',
                'composer update --no-dev --no-interaction --dry-run',
                'composer require a/b --update-no-dev --no-interaction --dry-run',
                'composer remove a/b --update-no-dev --no-interaction --dry-run',
                'composer reinstall a/b --no-interaction',
            ],
            [
                $subject->installFromLock()->command,
                $subject->updatePackages([])->command,
                $subject->requirePackages(['a/b'])->command,
                $subject->removePackages(['a/b'])->command,
                $subject->reinstallPackages(['a/b'])->command,
            ]
        );
    }

    /**
     * @param array<string, string> $files Path => content
     */
    private function createProject(array $files): void
    {
        $projectPath = Environment::getVarPath() . '/tests/project-' . bin2hex(random_bytes(4));
        $this->testFilesToDelete[] = $projectPath;
        foreach ($files as $path => $content) {
            $folder = dirname($projectPath . '/' . $path);
            if (!is_dir($folder)) {
                mkdir($folder, 0777, true);
            }
            file_put_contents($projectPath . '/' . $path, $content);
        }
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
    }

    private function createSubject(CliResult $result): ComposerService
    {
        $runner = self::createStub(CliRunner::class);
        $runner->method('run')->willReturn($result);

        return new ComposerService(new ComposerRunner($runner, self::createStub(ComposerBinaryProvider::class)));
    }
}

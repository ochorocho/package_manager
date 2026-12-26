<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\OperationLock;
use Ochorocho\PackageManager\Service\PackageOperationOrchestrator;
use Ochorocho\PackageManager\Tests\Unit\TemporaryProjectTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackageOperationOrchestratorTest extends UnitTestCase
{
    use TemporaryProjectTrait;

    protected bool $backupEnvironment = true;

    /**
     * @return \Generator<string, array{'require'|'update'|'remove', bool}>
     */
    public static function kinds(): \Generator
    {
        yield 'require' => ['require', true];
        yield 'update' => ['update', true];
        yield 'remove' => ['remove', false];
    }

    /**
     * @param 'require'|'update'|'remove' $kind
     */
    #[Test]
    #[DataProvider('kinds')]
    public function cachesAreFlushedAfterEveryChange(string $kind, bool $runsExtensionSetup): void
    {
        $result = $this->createOrchestrator($this->createResult(true))->execute($kind, ['b13/container'], false);

        self::assertTrue($result->ranCacheFlush());
        self::assertSame($runsExtensionSetup, $result->ranExtensionSetup());
    }

    #[Test]
    public function previewHasNoFollowUpSteps(): void
    {
        $result = $this->createOrchestrator($this->createResult(true))->execute('require', ['b13/container'], true);

        self::assertFalse($result->ranExtensionSetup());
        self::assertFalse($result->ranCacheFlush());
    }

    #[Test]
    public function failedExtensionSetupKeepsTheChangeAndStillFlushesTheCaches(): void
    {
        $orchestrator = $this->createOrchestrator($this->createResult(true), $this->createResult(false));

        $result = $orchestrator->execute('require', ['b13/container'], false);

        self::assertTrue($result->composer->success);
        self::assertFalse($result->extensionSetupSucceeded());
        self::assertTrue($result->ranCacheFlush());
    }

    #[Test]
    public function secondOperationIsRejectedWhileOneIsRunning(): void
    {
        $lock = new OperationLock(new LockFactory());
        $orchestrator = $this->createOrchestrator($this->createResult(true), null, $lock);

        $result = $lock->run(static fn() => $orchestrator->execute('update', ['b13/container'], true));

        self::assertFalse($result->composer->success);
        self::assertStringContainsString('still running', $result->composer->errorOutput);
        self::assertFalse($lock->isLocked());
    }

    #[Test]
    public function composerJsonIsRestoredIfTheResolvingTimedOut(): void
    {
        $file = $this->createFile('composer.json', '{"require": {}}');
        $orchestrator = $this->createOrchestrator(function () use ($file): ComposerResult {
            file_put_contents($file, '{"require": {"b13/container": "^3"}}');
            return $this->createResult(false, true);
        });

        $orchestrator->execute('require', ['b13/container'], true);

        self::assertSame('{"require": {}}', file_get_contents($file));
    }

    #[Test]
    public function composerJsonIsKeptIfTheLockFileWasAlreadyChanged(): void
    {
        $file = $this->createFile('composer.json', '{"require": {}}');
        $this->createFile('composer.lock', 'old');
        $orchestrator = $this->createOrchestrator(function () use ($file): ComposerResult {
            file_put_contents($file, '{"require": {"b13/container": "^3"}}');
            $this->createFile('composer.lock', 'new');
            return $this->createResult(false, true);
        });

        $orchestrator->execute('require', ['b13/container'], false);

        self::assertStringContainsString('b13/container', (string)file_get_contents($file));
    }

    private function createResult(bool $success, bool $timedOut = false): ComposerResult
    {
        return new ComposerResult($success, '', '', $success ? 0 : 1, false, '', $timedOut);
    }

    private function createOrchestrator(
        ComposerResult|\Closure $composer,
        ?ComposerResult $extensionSetup = null,
        ?OperationLock $lock = null
    ): PackageOperationOrchestrator {
        $service = self::createStub(ComposerService::class);
        foreach (['requirePackages', 'updatePackages', 'removePackages'] as $method) {
            $composer instanceof \Closure
                ? $service->method($method)->willReturnCallback($composer)
                : $service->method($method)->willReturn($composer);
        }
        $service->method('runExtensionSetup')->willReturn($extensionSetup ?? $this->createResult(true));
        $service->method('flushCache')->willReturn($this->createResult(true));

        return new PackageOperationOrchestrator(
            $service,
            $lock ?? new OperationLock(new LockFactory()),
            self::createStub(FrontendInterface::class)
        );
    }
}

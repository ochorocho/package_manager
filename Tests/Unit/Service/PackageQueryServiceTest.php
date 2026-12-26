<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Dto\ProcessResult;
use Ochorocho\PackageManager\Exception\ComposerCommandException;
use Ochorocho\PackageManager\Service\PackageQueryService;
use Ochorocho\PackageManager\Service\ProcessRunner;
use Ochorocho\PackageManager\Tests\Unit\TemporaryProjectTrait;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Cache\Backend\TransientMemoryBackend;
use TYPO3\CMS\Core\Cache\Frontend\VariableFrontend;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class PackageQueryServiceTest extends UnitTestCase
{
    use TemporaryProjectTrait;

    private const OUTDATED = '{"installed": [{"name": "psr/log", "version": "1.1.0", "latest": "3.0.2", "latest-status": "update-possible"}]}';

    protected bool $backupEnvironment = true;
    protected bool $resetSingletonInstances = true;

    #[Test]
    public function failedUpdateCheckIsAnErrorAndNotCached(): void
    {
        $service = $this->createService(
            ProcessResult::failure('Could not connect'),
            new ProcessResult(true, self::OUTDATED, '', 0)
        );

        try {
            $service->getOutdatedPackagesCached();
            self::fail('The failure was not reported');
        } catch (ComposerCommandException $e) {
            self::assertSame('Could not connect', $e->getMessage());
        }
        self::assertSame(
            ['psr/log' => ['current' => '1.1.0', 'latest' => '3.0.2', 'latestStatus' => 'update-possible']],
            $service->getOutdatedPackagesCached()
        );
    }

    #[Test]
    public function successfulUpdateCheckIsCached(): void
    {
        $service = $this->createService(
            new ProcessResult(true, self::OUTDATED, '', 0),
            ProcessResult::failure('The second call was not answered from the cache')
        );

        self::assertSame($service->getOutdatedPackagesCached(), $service->getOutdatedPackagesCached());
    }

    #[Test]
    public function errorMessageHasNoComposerBoilerplate(): void
    {
        $errorOutput = <<<'TXT'

            In ShowCommand.php line 333:

              Package "nope/nope" not found

            show [--all] [--locked] [-i|--installed]
            TXT;

        $this->expectExceptionMessageMatches('/^Package "nope\/nope" not found$/');
        $this->createService(ProcessResult::failure($errorOutput))->getPackageInfo('nope/nope');
    }

    #[Test]
    public function invalidJsonIsAnError(): void
    {
        $this->expectException(ComposerCommandException::class);
        $this->createService(new ProcessResult(true, 'Deprecated: …', '', 0))->getDependencyTree();
    }

    #[Test]
    public function onlyTypo3PackagesAreReturned(): void
    {
        $this->createFile('vendor/composer/installed.json', '{"packages": [
            {"name": "psr/log", "type": "library", "version": "3.0.2"},
            {"name": "typo3/cms-core", "type": "typo3-cms-framework", "version": "v14.3.0"},
            {"name": "b13/container", "type": "typo3-cms-extension", "version": "3.2.0"}
        ]}');

        self::assertSame(['typo3/cms-core', 'b13/container'], array_keys($this->createService()->getInstalledTypo3Packages()));
    }

    private function createService(ProcessResult ...$results): PackageQueryService
    {
        $processRunner = self::createStub(ProcessRunner::class);
        $processRunner->method('runComposer')->willReturnOnConsecutiveCalls(...$results);
        $backend = new TransientMemoryBackend();
        $cache = new VariableFrontend('package_manager', $backend);
        $backend->setCache($cache);

        return new PackageQueryService($processRunner, $cache);
    }
}

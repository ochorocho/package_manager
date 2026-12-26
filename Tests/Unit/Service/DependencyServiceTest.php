<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\DependencyService;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class DependencyServiceTest extends UnitTestCase
{
    #[Test]
    public function dependentsAreParsed(): void
    {
        $output = <<<'TXT'
            __root__                dev-main requires (for development) friendsofphp/php-cs-fixer (^3.64)
            typo3/coding-standards  v0.8.0   requires                   friendsofphp/php-cs-fixer (^3.0 || ^4.0)
            friendsofphp/php-cs-fixer v3.9.0 replaces                   old/name (self.version)
            TXT;

        $dependents = $this->createSubject(new CliResult(true, $output, '', 0))->getDependents('friendsofphp/php-cs-fixer');

        self::assertSame(['requires (for development)', 'requires'], array_column($dependents, 'relation'));
        self::assertSame(['^3.64', '^3.0 || ^4.0'], array_column($dependents, 'constraint'));
    }

    #[Test]
    public function packageNothingDependsOnIsNoFailure(): void
    {
        $result = new CliResult(false, '', 'There is no installed package depending on "a/b"', 1);

        self::assertSame([], $this->createSubject($result)->getDependents('a/b'));
    }

    #[Test]
    public function failedCheckNamesTheReason(): void
    {
        $error = "\nIn BaseDependencyCommand.php line 102:\n   \n  Could not find package \"a/b\" in your project  \n   \nwhy [-r]";

        $this->expectException(ComposerCommandFailedException::class);
        $this->expectExceptionMessage('"composer why" failed: Could not find package "a/b" in your project');

        $this->createSubject(new CliResult(false, '', $error, 1))->getDependents('a/b');
    }

    #[Test]
    public function blockersAreNoFailure(): void
    {
        $result = new CliResult(false, 'c/d 1.0.0 requires a/b (^1.0) ', 'Not finding what you were looking for?', 1);

        $check = $this->createSubject($result)->getBlockers('a/b', '2.0.0');

        self::assertTrue($check['versionFound']);
        self::assertSame(['c/d'], array_column($check['blockers'], 'package'));
    }

    #[Test]
    public function unknownVersionIsReported(): void
    {
        $result = new CliResult(false, '', 'Package "a/b" could not be found with constraint "99", results below will most likely be incomplete.', 1);

        self::assertSame(['blockers' => [], 'versionFound' => false], $this->createSubject($result)->getBlockers('a/b', '99'));
    }

    #[Test]
    public function installableVersionHasNoBlockers(): void
    {
        self::assertSame(
            ['blockers' => [], 'versionFound' => true],
            $this->createSubject(new CliResult(true, '', '', 0))->getBlockers('a/b', '1.1')
        );
    }

    private function createSubject(CliResult $result): DependencyService
    {
        $composerService = self::createStub(ComposerService::class);
        $composerService->method('runComposer')->willReturn($result);

        return new DependencyService($composerService);
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Service\ComposerOutputParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * The output was recorded with Composer 2.11.4
 */
final class ComposerOutputParserTest extends UnitTestCase
{
    #[Test]
    public function operationsAreReadFromTheErrorOutput(): void
    {
        $errorOutput = <<<'TXT'
            ./composer.json has been updated
            Running composer update psr/log --with-all-dependencies
            Loading composer repositories with package information
            Updating dependencies
            Lock file operations: 1 install, 1 update, 1 removal
              - Removing psr/http-factory (1.1.0)
              - Upgrading psr/log (1.1.0 => 3.0.2)
              - Locking psr/container (2.0.2)
            Installing dependencies from lock file (including require-dev)
            Package operations: 1 install, 1 update, 1 removal
              - Removing psr/http-factory (1.1.0)
              - Upgrading psr/log (1.1.0 => 3.0.2)
              - Installing psr/container (2.0.2)
            TXT;

        $result = (new ComposerOutputParser())->parse('', $errorOutput);

        self::assertSame([
            ['action' => 'removing', 'package' => 'psr/http-factory', 'version' => '1.1.0'],
            ['action' => 'upgrading', 'package' => 'psr/log', 'version' => '1.1.0', 'newVersion' => '3.0.2'],
            ['action' => 'installing', 'package' => 'psr/container', 'version' => '2.0.2'],
        ], $result['operations']);
        self::assertSame('Packages: 1 to install, 1 to update, 1 to remove.', $result['summary']);
        self::assertSame([], $result['errors']);
    }

    #[Test]
    public function nothingToDoIsNoError(): void
    {
        $result = (new ComposerOutputParser())->parse('', "Nothing to modify in lock file\nNothing to install, update or remove\n");

        self::assertSame('No changes required.', $result['summary']);
        self::assertSame([], $result['errors']);
    }

    /**
     * @return \Generator<string, array{string, string}>
     */
    public static function failures(): \Generator
    {
        yield 'conflict' => [
            "Your requirements could not be resolved to an installable set of packages.\n\n  Problem 1\n    - Root composer.json requires psr/log 9.0",
            'Dependency conflict',
        ];
        yield 'blocked by security advisories' => [
            'Root composer.json requires guzzlehttp/psr7 2.4.0, found guzzlehttp/psr7[2.4.0] but these were not loaded, because they are affected by security advisories ("PKSA-hrz5")',
            'guzzlehttp/psr7',
        ];
        yield 'unknown error' => ['No PHP CLI binary for PHP 8.3 was found.', 'No PHP CLI binary for PHP 8.3 was found.'];
        yield 'no output' => ['', 'without a message'];
    }

    #[Test]
    #[DataProvider('failures')]
    public function failureAlwaysHasAnError(string $errorOutput, string $expected): void
    {
        $result = (new ComposerOutputParser())->parse('', $errorOutput, false);

        self::assertStringContainsString($expected, implode("\n", $result['errors']));
        self::assertNotSame('No changes required.', $result['summary']);
    }
}

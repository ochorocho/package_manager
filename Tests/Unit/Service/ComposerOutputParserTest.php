<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Service\ComposerOutputParser;
use Ochorocho\PackageManager\Tests\Unit\Fixtures\EnglishLabels;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class ComposerOutputParserTest extends UnitTestCase
{
    #[Test]
    public function operationsAreReadFromErrorOutputAndListedOnce(): void
    {
        $errorOutput = <<<'OUT'
            Lock file operations: 1 install, 2 updates, 1 removal
              - Removing vendor/old (1.0.0)
              - Upgrading psr/log (1.1.0 => 1.1.4)
              - Downgrading vendor/down (v2.0.0 => v1.0.0)
              - Locking vendor/new (dev-main 1234567)
            Package operations: 1 install, 2 updates, 1 removal
              - Removing vendor/old (1.0.0)
              - Upgrading psr/log (1.1.0 => 1.1.4)
              - Downgrading vendor/down (v2.0.0 => v1.0.0)
              - Installing vendor/new (dev-main 1234567)
            OUT;

        $result = (new ComposerOutputParser(new EnglishLabels()))->parse('', $errorOutput);

        self::assertSame([
            ['action' => 'removing', 'package' => 'vendor/old', 'version' => '1.0.0'],
            ['action' => 'updating', 'package' => 'psr/log', 'version' => '1.1.0', 'newVersion' => '1.1.4'],
            ['action' => 'downgrading', 'package' => 'vendor/down', 'version' => 'v2.0.0', 'newVersion' => 'v1.0.0'],
            ['action' => 'installing', 'package' => 'vendor/new', 'version' => 'dev-main 1234567'],
        ], $result['operations']);
        self::assertSame('1 to install, 1 to update, 1 to downgrade, 1 to remove', $result['summary']);
    }

    #[Test]
    public function colorsAreIgnored(): void
    {
        $output = "\e[32m./composer.json would be updated with:\e[39m\n\e[32m - require.a/b: ^1.2\e[39m\n";
        $errorOutput = "  - Upgrading \e[32mpsr/log\e[39m (\e[33m1.1.0\e[39m => \e[33m1.1.4\e[39m)\n"
            . "\e[30;43mWarning: Be careful.\e[39;49m\n"
            . "\e[37;41m  Could not find a matching version of package a/nope. Check it.  \e[39;49m\n";

        $result = (new ComposerOutputParser(new EnglishLabels()))->parse($output, $errorOutput, false);

        self::assertSame([
            ['action' => 'updating', 'package' => 'psr/log', 'version' => '1.1.0', 'newVersion' => '1.1.4'],
            ['action' => 'bumping', 'package' => 'a/b', 'version' => '^1.2'],
        ], $result['operations']);
        self::assertSame(['Be careful.'], $result['warnings']);
        self::assertCount(1, $result['errors']);
        self::assertStringContainsString('a/nope', $result['errors'][0]);
    }

    #[Test]
    public function raisedVersionsAreOperations(): void
    {
        $output = "./composer.json would be updated with:\n - require.a/b: ^1.2\n - require-dev.c/d: ^3.4 || ^4.0\n";

        self::assertSame(
            [
                ['action' => 'bumping', 'package' => 'a/b', 'version' => '^1.2'],
                ['action' => 'bumping', 'package' => 'c/d', 'version' => '^3.4 || ^4.0'],
            ],
            (new ComposerOutputParser(new EnglishLabels()))->parse($output, '')['operations']
        );
    }

    #[Test]
    public function outputWithoutOperationsMeansNoChanges(): void
    {
        $result = (new ComposerOutputParser(new EnglishLabels()))->parse('', 'Nothing to install, update or remove');

        self::assertSame('No changes required.', $result['summary']);
    }

    #[Test]
    public function abandonedPackagesAreWarnings(): void
    {
        $result = (new ComposerOutputParser(new EnglishLabels()))->parse('', "Package a/b is abandoned, you should avoid using it. Use c/d instead.\nWarning: Something else\n");

        self::assertSame(
            ['Package a/b is abandoned, you should avoid using it. Use c/d instead.', 'Something else'],
            $result['warnings']
        );
    }

    #[Test]
    public function unknownPackageIsReportedWithItsName(): void
    {
        $result = (new ComposerOutputParser(new EnglishLabels()))->parse('', <<<'OUT'
            In PackageDiscoveryTrait.php line 421:

              Could not find a matching version of package foo-nope/bar-nope. Check the package spelling, your version constraint and that the package is available in a stability which matches your minimum-stability (stable).
            OUT, false);

        self::assertSame(['Package "foo-nope/bar-nope" was not found, or has no version that fits your project.'], $result['errors']);
    }

    #[Test]
    public function dependencyConflictListsTheProblems(): void
    {
        $result = (new ComposerOutputParser(new EnglishLabels()))->parse('', <<<'OUT'
            Your requirements could not be resolved to an installable set of packages.

              Problem 1
                - Root composer.json requires monolog/monolog ^3 -> satisfiable by monolog/monolog[3.0.0].
                - monolog/monolog 3.0.0 requires psr/log ^2.0 -> found psr/log[2.0.0] but it conflicts with your root composer.json require (^1.1).
            OUT, false);

        self::assertCount(3, $result['errors']);
        self::assertStringStartsWith('The package does not fit', $result['errors'][0]);
        self::assertStringContainsString('conflicts with your root composer.json', $result['errors'][2]);
        self::assertSame([], $result['operations']);
    }

    /**
     * Composer pads the lines of an exception and breaks the long ones.
     */
    #[Test]
    public function unmetPlatformRequirementsAreNamed(): void
    {
        $output = implode("\n", [
            "Cannot use a/b's latest version 1.1.0 as it requires php ^8.5 which is not satisfied by your platform.",
            '',
            'In PackageDiscoveryTrait.php line 363:',
            str_repeat(' ', 40),
            '  Package a/b has requirements incompatible with your PHP version, PHP extensions and Composer  ',
            '   version:                             ',
            '    - a/b 1.1.0 requires php ^8.5 which does not match your installed version  ',
            '  8.3.37.                               ',
            '    - a/b 1.1.0 requires ext-foo * but it is not present.  ',
            str_repeat(' ', 40),
            '',
            'require [--dev] [--dry-run]',
        ]);

        self::assertSame([
            'The package does not fit the PHP version or PHP extensions of the server:',
            'a/b 1.1.0 requires php ^8.5 which does not match your installed version 8.3.37.',
            'a/b 1.1.0 requires ext-foo * but it is not present.',
        ], (new ComposerOutputParser(new EnglishLabels()))->parse('', $output, false)['errors']);
    }

    #[Test]
    public function unknownFailureIsNotReportedAsNoChanges(): void
    {
        $result = (new ComposerOutputParser(new EnglishLabels()))->parse('', 'Segmentation fault', false);

        self::assertSame([], $result['errors']);
        self::assertStringStartsWith('Composer failed', $result['summary']);
    }
}

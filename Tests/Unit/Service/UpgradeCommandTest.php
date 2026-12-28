<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Service\UpgradeCommand;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class UpgradeCommandTest extends UnitTestCase
{
    private const CORE = ['typo3/cms-core', 'typo3/cms-backend', 'typo3/cms-lowlevel'];

    #[Test]
    public function allPackagesOfTheProjectThatNeedTypo3AreNamed(): void
    {
        $command = $this->create('v15.4.1', ['php', 'typo3/cms-core', 'typo3/cms-backend', 'a/update', 'a/ready', 'a/blocked', 'a/local', 'a/local-ready'], []);

        // Not "typo3/cms-lowlevel" and "a/indirect", which are no requirements of the project,
        // and no local packages: Composer finds no stable version of them.
        self::assertSame(['typo3/cms-core:^15.4', 'typo3/cms-backend:^15.4', 'a/update', 'a/ready', 'a/blocked'], $command->packages);
        self::assertSame(
            ['composer require "typo3/cms-core:^15.4" "typo3/cms-backend:^15.4" a/update a/ready a/blocked --with-all-dependencies'],
            $command->commands
        );
    }

    #[Test]
    public function developmentPackagesStayInTheirSection(): void
    {
        $command = $this->create('v15.4.1', ['typo3/cms-core', 'a/ready'], ['typo3/cms-lowlevel', 'a/update']);

        self::assertSame([
            'composer require --no-update "typo3/cms-core:^15.4"',
            'composer require --dev --no-update "typo3/cms-lowlevel:^15.4" "a/update:^2.1.0"',
            'composer update typo3/cms-core a/ready typo3/cms-lowlevel a/update --with-all-dependencies',
        ], $command->commands);
        self::assertSame(['typo3/cms-core:^15.4', 'a/ready', 'typo3/cms-lowlevel:^15.4', 'a/update:^2.1.0'], $command->packages);
    }

    #[Test]
    public function developmentVersionIsUsedAsItIs(): void
    {
        self::assertSame(['typo3/cms-core:15.0.x-dev'], $this->create('15.0.x-dev', ['typo3/cms-core'], [])->packages);
    }

    /**
     * @param list<string> $require
     * @param list<string> $requireDev
     */
    private function create(string $version, array $require, array $requireDev): UpgradeCommand
    {
        $package = static fn(string $name, string $status, string $newVersion = '', bool $isFixed = false): array => [
            'name' => $name, 'version' => '1.0.0', 'status' => $status, 'constraint' => '^14', 'newVersion' => $newVersion, 'isFixed' => $isFixed,
        ];

        return UpgradeCommand::create($version, ['require' => $require, 'require-dev' => $requireDev], self::CORE, [
            $package('a/update', 'update', 'v2.1.0'),
            $package('a/ready', 'ready'),
            $package('a/blocked', 'blocked'),
            $package('a/local', 'local', isFixed: true),
            $package('a/local-ready', 'ready', isFixed: true),
            $package('a/indirect', 'ready'),
        ]);
    }
}

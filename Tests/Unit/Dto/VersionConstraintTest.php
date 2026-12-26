<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Dto;

use Ochorocho\PackageManager\Dto\VersionConstraint;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class VersionConstraintTest extends UnitTestCase
{
    #[Test]
    #[TestWith(['1.2.3'])]
    #[TestWith(['^2.0 || ^3.0'])]
    #[TestWith(['>=1.0,<2.0'])]
    #[TestWith(['1.*@beta'])]
    #[TestWith(['dev-feature/name#a1b2c3'])]
    #[TestWith(['*'])]
    public function constraintsOfComposerAreValid(string $constraint): void
    {
        self::assertTrue(VersionConstraint::isValid($constraint));
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['--working-dir=/tmp'])]
    #[TestWith(['-1'])]
    #[TestWith([' 1.0'])]
    #[TestWith(["1.0\n"])]
    #[TestWith(['1.0; id'])]
    #[TestWith(['$(id)'])]
    public function optionsAndOtherCharactersAreInvalid(string $constraint): void
    {
        self::assertFalse(VersionConstraint::isValid($constraint));
    }

    #[Test]
    public function lengthIsLimited(): void
    {
        self::assertTrue(VersionConstraint::isValid(str_repeat('1', 100)));
        self::assertFalse(VersionConstraint::isValid(str_repeat('1', 101)));
    }
}

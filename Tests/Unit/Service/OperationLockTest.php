<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Tests\Unit\Service;

use Ochorocho\PackageManager\Exception\OperationInProgressException;
use Ochorocho\PackageManager\Service\OperationLock;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

final class OperationLockTest extends UnitTestCase
{
    #[Test]
    public function secondOperationIsRejectedWhileTheFirstOneRuns(): void
    {
        $lock = new OperationLock(new LockFactory());

        $this->expectException(OperationInProgressException::class);

        $lock->run(static fn(): bool => $lock->run(static fn(): bool => true));
    }

    #[Test]
    public function lockIsReleasedAfterFailedOperation(): void
    {
        $lock = new OperationLock(new LockFactory());
        try {
            $lock->run(static fn() => throw new \LogicException('Failed', 1798318003));
        } catch (\LogicException) {
        }

        self::assertSame('done', $lock->run(static fn(): string => 'done'));
    }
}

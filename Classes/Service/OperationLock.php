<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Exception\OperationLockedException;
use TYPO3\CMS\Core\Locking\Exception\LockAcquireWouldBlockException;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;

/**
 * Allows only one process at a time to change composer.json and the packages
 *
 * This includes previews: `composer require --dry-run` changes composer.json
 * temporarily.
 */
class OperationLock
{
    private const CAPABILITIES = LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE
        | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK;

    public function __construct(
        private readonly LockFactory $lockFactory,
    ) {}

    /**
     * @template T
     * @param \Closure(): T $operation
     * @return T
     * @throws OperationLockedException
     */
    public function run(\Closure $operation): mixed
    {
        $lock = $this->lockFactory->createLocker('package_manager_operation', self::CAPABILITIES);
        try {
            $isAcquired = $lock->acquire(self::CAPABILITIES);
        } catch (LockAcquireWouldBlockException) {
            $isAcquired = false;
        }
        if (!$isAcquired) {
            throw new OperationLockedException('Another package operation is still running. Try again when it is finished.', 1798300805);
        }

        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    public function isLocked(): bool
    {
        try {
            $this->run(static fn(): bool => true);
        } catch (OperationLockedException) {
            return true;
        }

        return false;
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Exception\OperationInProgressException;
use TYPO3\CMS\Core\Locking\Exception\LockAcquireWouldBlockException;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;

/**
 * Allows one Composer operation at a time, across browser tabs and users.
 *
 * Dry runs need it as well: "composer require --dry-run" changes composer.json
 * and reverts it afterwards.
 */
class OperationLock
{
    private const IDENTIFIER = 'package_manager_operation';

    public function __construct(
        private readonly LockFactory $lockFactory,
    ) {}

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     * @throws OperationInProgressException
     */
    public function run(callable $operation): mixed
    {
        $mode = LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK;
        $lock = $this->lockFactory->createLocker(self::IDENTIFIER, $mode);

        try {
            $acquired = $lock->acquire($mode);
        } catch (LockAcquireWouldBlockException) {
            $acquired = false;
        }
        if (!$acquired) {
            throw new OperationInProgressException(
                'Another package operation is still running. Please try again when it is finished.',
                1798318001
            );
        }

        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

enum OperationState: string
{
    /** The process was started, but did not report yet */
    case Starting = 'starting';
    case Running = 'running';
    case Finished = 'finished';
    /** The process ended without a result */
    case Aborted = 'aborted';

    public function isDone(): bool
    {
        return $this === self::Finished || $this === self::Aborted;
    }
}

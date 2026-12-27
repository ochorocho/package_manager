<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Exception;

/**
 * A repository could not be searched
 */
final class SearchFailedException extends \RuntimeException
{
    /**
     * @param int|null $httpStatus Null if there was no usable answer
     */
    public function __construct(string $message, int $code, public readonly ?int $httpStatus = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}

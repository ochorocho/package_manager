<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Exception;

/**
 * Another request is already changing composer.json or the installed packages
 */
class OperationInProgressException extends \RuntimeException {}

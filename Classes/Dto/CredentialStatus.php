<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

/**
 * Result of a check of credentials. The labels are "auth.status.<value>".
 */
enum CredentialStatus: string
{
    case Valid = 'valid';
    case Invalid = 'invalid';
    /** Says nothing about the credentials */
    case Unreachable = 'unreachable';
    /** The server does not say whether they are valid, such as for a missing permission */
    case Unclear = 'unclear';
    case NotCheckable = 'notCheckable';
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

/**
 * Why a remote repository could not be confirmed. The labels are "error.repositoryProblem.<value>".
 */
enum RepositoryProblem: string
{
    case NotFound = 'notFound';
    case LoginRequired = 'loginRequired';
    case Unreachable = 'unreachable';
    case UnknownHostKey = 'unknownHostKey';
    case NoComposerRepository = 'noComposerRepository';
    case NoGitRepository = 'noGitRepository';
}

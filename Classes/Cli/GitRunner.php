<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Cli;

use Ochorocho\PhpCliDetector\CgiRuntime;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Asks Git about repositories that are only available with SSH
 */
class GitRunner
{
    private const TIMEOUT = 15;

    /**
     * Never waits for an input. The SSH configuration of the server is used, as Composer does.
     */
    private const ENVIRONMENT = [
        'GIT_ALLOW_PROTOCOL' => 'ssh',
        'GIT_TERMINAL_PROMPT' => '0',
        'SSH_ASKPASS_REQUIRE' => 'never',
        'LC_ALL' => 'C',
    ];

    public function readRemote(string $url): CliResult
    {
        $process = new Process(
            ['git', 'ls-remote', '--quiet', '--', $url, 'HEAD'],
            Environment::getProjectPath(),
            self::ENVIRONMENT + CgiRuntime::getCleanEnvironment()
        );
        $process->setTimeout(self::TIMEOUT);
        try {
            $process->run();
        } catch (ExceptionInterface $e) {
            return new CliResult(false, '', $e->getMessage(), 1);
        }

        return new CliResult($process->isSuccessful(), $process->getOutput(), $process->getErrorOutput(), $process->getExitCode() ?? 1);
    }
}

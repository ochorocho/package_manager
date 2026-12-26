<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Cli;

use Ochorocho\PhpCliDetector\CgiRuntime;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Runs PHP scripts such as Composer and the TYPO3 CLI. The only place that
 * starts such processes, so all of them use the same PHP binary.
 */
class CliRunner
{
    public function __construct(
        private readonly PhpBinaryProvider $phpBinaryProvider,
    ) {}

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     */
    public function run(string $script, array $arguments, int $timeout, array $environment = []): CliResult
    {
        $phpBinary = $this->phpBinaryProvider->get();
        if ($phpBinary->path === null) {
            return new CliResult(false, '', (string)$phpBinary->error, 1);
        }

        if (!$phpBinary->isCgi) {
            return $this->execute([$phpBinary->path, $script, ...$arguments], $timeout, $environment);
        }

        $wrapper = CgiRuntime::createWrapperScript($script, [$script, ...$arguments]);
        try {
            $result = $this->execute(CgiRuntime::buildCommand($phpBinary->path, $wrapper), $timeout, $environment);
        } finally {
            // Contains all arguments, which may include credentials.
            unlink($wrapper);
        }

        return new CliResult(
            $result->success,
            CgiRuntime::stripHeaders($result->output),
            $result->errorOutput,
            $result->exitCode
        );
    }

    /**
     * True for a PHP file or PHAR. A shell wrapper can't be passed to a PHP binary.
     */
    public static function isPhpScript(string $path): bool
    {
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }
        $start = file_get_contents($path, false, null, 0, 1024);
        return $start !== false && preg_match('/\A(?:#![^\n]*\n)?\s*<\?php\b/', $start) === 1;
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     */
    private function execute(array $command, int $timeout, array $environment): CliResult
    {
        $process = new Process(
            $command,
            Environment::getProjectPath(),
            $environment + CgiRuntime::getCleanEnvironment()
        );
        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return new CliResult(
                false,
                $process->getOutput(),
                trim($process->getErrorOutput() . "\n" . sprintf('The command was stopped after %d seconds.', $timeout)),
                $process->getExitCode() ?? 1
            );
        }

        return new CliResult(
            $process->isSuccessful(),
            $process->getOutput(),
            $process->getErrorOutput(),
            $process->getExitCode() ?? 1
        );
    }
}

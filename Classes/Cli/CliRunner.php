<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Cli;

use Ochorocho\PhpCliDetector\CgiRuntime;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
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
        return $this->runAll($script, [$arguments], $timeout, $environment)[0];
    }

    /**
     * Run a script several times at once, and wait for all of them
     *
     * @template TKey of array-key
     * @param array<TKey, list<string>> $argumentLists
     * @param array<string, string> $environment
     * @return array<TKey, CliResult>
     */
    public function runAll(string $script, array $argumentLists, int $timeout, array $environment = []): array
    {
        $phpBinary = $this->phpBinaryProvider->get();
        $path = $phpBinary->path;
        if ($path === null) {
            return array_map(static fn(): CliResult => new CliResult(false, '', (string)$phpBinary->error, 1), $argumentLists);
        }

        $wrappers = [];
        try {
            $processes = [];
            foreach ($argumentLists as $key => $arguments) {
                $command = [$path, $script, ...$arguments];
                if ($phpBinary->isCgi) {
                    $wrappers[] = $wrapper = CgiRuntime::createWrapperScript($script, [$script, ...$arguments]);
                    $command = CgiRuntime::buildCommand($path, $wrapper);
                }
                $processes[$key] = $this->startProcess($command, $timeout, $environment);
            }
            $results = array_map(fn(Process $process): CliResult => $this->waitFor($process, $timeout), $processes);
        } finally {
            // Contain all arguments, which may include credentials.
            array_map(unlink(...), $wrappers);
        }

        return $phpBinary->isCgi ? array_map($this->withoutHeaders(...), $results) : $results;
    }

    /**
     * Start a script that keeps running after the current request, and don't wait for it
     *
     * @param list<string> $arguments No credentials: other users of the server can see them
     * @param array<string, string> $environment
     * @return string|null The reason why it could not be started
     */
    public function start(string $script, array $arguments, string $logFile, array $environment = []): ?string
    {
        $phpBinary = $this->phpBinaryProvider->get();
        if ($phpBinary->path === null) {
            return (string)$phpBinary->error;
        }

        $command = [$phpBinary->path, $script, ...$arguments];
        $cleanUp = '';
        if ($phpBinary->isCgi) {
            $wrapper = CgiRuntime::createWrapperScript($script, [$script, ...$arguments]);
            $command = CgiRuntime::buildCommand($phpBinary->path, $wrapper);
            $cleanUp = '; rm -f ' . escapeshellarg($wrapper);
        }

        $process = Process::fromShellCommandline(
            implode(' ', array_map(escapeshellarg(...), $command)) . ' > ' . escapeshellarg($logFile) . ' 2>&1' . $cleanUp,
            Environment::getProjectPath(),
            $environment + CgiRuntime::getCleanEnvironment()
        );
        // Otherwise Symfony stops the process at the end of the request.
        $process->setOptions(['create_new_console' => true]);
        $process->setTimeout(null);
        $process->disableOutput();
        try {
            $process->start();
        } catch (ProcessRuntimeException $e) {
            return $e->getMessage();
        }

        return null;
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
    private function startProcess(array $command, int $timeout, array $environment): Process
    {
        $process = new Process(
            $command,
            Environment::getProjectPath(),
            $environment + CgiRuntime::getCleanEnvironment()
        );
        $process->setTimeout($timeout);
        $process->start();

        return $process;
    }

    private function waitFor(Process $process, int $timeout): CliResult
    {
        try {
            $process->wait();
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

    private function withoutHeaders(CliResult $result): CliResult
    {
        return new CliResult(
            $result->success,
            CgiRuntime::stripHeaders($result->output),
            $result->errorOutput,
            $result->exitCode
        );
    }
}

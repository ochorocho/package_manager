<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\PhpBinary;
use Ochorocho\PackageManager\Dto\ProcessResult;
use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Ochorocho\PackageManager\Exception\PhpBinaryException;
use Ochorocho\PhpCliDetector\CgiRuntime;
use Symfony\Component\Process\Process;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Runs Composer and the TYPO3 CLI with the PHP version of the backend
 *
 * A missing PHP or Composer binary is reported like a failed process.
 */
class ProcessRunner
{
    public function __construct(
        private readonly PhpBinaryService $phpBinaryService,
        private readonly ComposerBinaryLocator $composerBinaryLocator,
    ) {}

    /**
     * @param list<string> $arguments
     */
    public function runComposer(array $arguments, int $timeout): ProcessResult
    {
        try {
            return $this->run($this->composerBinaryLocator->locate(), $arguments, $timeout);
        } catch (ComposerNotFoundException|PhpBinaryException $e) {
            return ProcessResult::failure($e->getMessage());
        }
    }

    /**
     * @param list<string> $arguments
     */
    public function runTypo3(array $arguments, int $timeout): ProcessResult
    {
        try {
            return $this->run($this->composerBinaryLocator->getBinDir() . '/typo3', $arguments, $timeout);
        } catch (PhpBinaryException $e) {
            return ProcessResult::failure($e->getMessage());
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function run(string $script, array $arguments, int $timeout): ProcessResult
    {
        $php = $this->phpBinaryService->getBinary();
        if ($php->isCgi) {
            return $this->runWithCgi($php, $script, $arguments, $timeout);
        }

        $process = $this->createProcess([$php->path, $script, ...$arguments], $timeout);
        $process->run();

        return $this->createResult($process, $process->getOutput());
    }

    /**
     * @param list<string> $arguments
     */
    private function runWithCgi(PhpBinary $php, string $script, array $arguments, int $timeout): ProcessResult
    {
        $wrapper = CgiRuntime::createWrapperScript($script, [$script, ...$arguments]);
        try {
            $process = $this->createProcess(CgiRuntime::buildCommand($php->path, $wrapper), $timeout);
            $process->run();
        } finally {
            // Contains the arguments, which can include credentials
            @unlink($wrapper);
        }

        return $this->createResult($process, CgiRuntime::stripHeaders($process->getOutput()));
    }

    /**
     * @param list<string> $command
     */
    private function createProcess(array $command, int $timeout): Process
    {
        $environment = ['NO_COLOR' => '1'] + CgiRuntime::getCleanEnvironment();
        if (getenv('COMPOSER_HOME') === false) {
            $environment['COMPOSER_HOME'] = Environment::getVarPath() . '/composer';
        }

        return new Process($command, Environment::getProjectPath(), $environment, null, $timeout);
    }

    private function createResult(Process $process, string $output): ProcessResult
    {
        return new ProcessResult(
            success: $process->isSuccessful(),
            output: $output,
            errorOutput: $process->getErrorOutput(),
            exitCode: $process->getExitCode() ?? 1,
        );
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Cli\CliRunner;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Runs Composer and the TYPO3 command line with the matching PHP binary
 */
class ComposerRunner
{
    private const INFO_TIMEOUT = 120;

    public function __construct(
        private readonly CliRunner $cliRunner,
        private readonly ComposerBinaryProvider $binaryProvider,
    ) {}

    /**
     * @param list<string> $arguments Composer arguments (without the binary)
     */
    public function run(array $arguments, int $timeout = self::INFO_TIMEOUT): CliResult
    {
        return $this->cliRunner->run($this->binaryProvider->getPath(), $arguments, $timeout, $this->getEnvironment());
    }

    /**
     * Run several commands at once. Only for commands that change nothing.
     *
     * @template TKey of array-key
     * @param array<TKey, list<string>> $argumentLists
     * @return array<TKey, CliResult>
     */
    public function runAll(array $argumentLists): array
    {
        return $this->cliRunner->runAll($this->binaryProvider->getPath(), $argumentLists, self::INFO_TIMEOUT, $this->getEnvironment());
    }

    /**
     * Run a Composer command that returns JSON
     *
     * @param list<string> $arguments
     * @return array<string, mixed>
     * @throws ComposerCommandFailedException
     */
    public function runJson(array $arguments): array
    {
        $result = $this->run([...$arguments, '--format=json', '--no-interaction', '--no-ansi']);
        $data = $result->success ? json_decode($result->output, true) : null;
        if (!is_array($data)) {
            throw new ComposerCommandFailedException(
                sprintf('"composer %s" failed: %s', $arguments[0], trim($result->errorOutput)),
                1798318002
            );
        }

        return $data;
    }

    /**
     * @param list<string> $arguments
     */
    public function runTypo3(array $arguments, int $timeout): CliResult
    {
        return $this->cliRunner->run($this->getTypo3Binary(), $arguments, $timeout, $this->getEnvironment());
    }

    /**
     * Start a TYPO3 command that keeps running after the current request
     *
     * @param list<string> $arguments
     * @return string|null The reason why it could not be started
     */
    public function startTypo3(array $arguments, string $logFile): ?string
    {
        // The context may be set in the web server only.
        $environment = ['TYPO3_CONTEXT' => (string)Environment::getContext()] + $this->getEnvironment();

        return $this->cliRunner->start($this->getTypo3Binary(), $arguments, $logFile, $environment);
    }

    public function getComposerHome(): string
    {
        $home = getenv('COMPOSER_HOME');

        return $home !== false ? $home : Environment::getVarPath() . '/composer';
    }

    private function getTypo3Binary(): string
    {
        return $this->binaryProvider->getBinDir() . '/typo3';
    }

    /**
     * @return array<string, string>
     */
    private function getEnvironment(): array
    {
        return [
            'COMPOSER_HOME' => $this->getComposerHome(),
            'NO_COLOR' => '1',
            // Keep error messages on one line, so they can be parsed
            'COLUMNS' => '1000',
        ];
    }
}

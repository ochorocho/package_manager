<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Cli\AnsiText;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Checks the Composer setup and the PHP of the server
 */
class DiagnosisService
{
    private const TIMEOUT = 120;
    /** Facts between the checks, which are no result of the check before */
    private const INFORMATION = '/^(Composer version|PHP version|PHP binary path|OpenSSL version|curl version|zip|Active plugins)\b/';

    public function __construct(
        private readonly ComposerRunner $composer,
        private readonly ComposerBinaryProvider $binaryProvider,
    ) {}

    /**
     * Get detailed composer binary information for the UI
     *
     * @return array{
     *     binaryPath: string,
     *     resolutionMethod: string,
     *     version: string,
     *     releasedAt: string,
     *     isDownloaded: bool,
     *     fullVersionOutput: string,
     *     composerHome: string,
     *     projectPath: string,
     * }
     */
    public function getComposerBinaryInfo(): array
    {
        $versionOutput = trim($this->composer->run(['--version'], self::TIMEOUT)->output);
        // "Composer version 2.7.1 2024-02-09 15:26:28"
        $version = preg_match('/Composer version (\S+)/', $versionOutput, $matches) === 1 ? $matches[1] : 'Unknown';

        return [
            'binaryPath' => $this->binaryProvider->getPath(),
            'resolutionMethod' => $this->binaryProvider->getResolutionMethod(),
            'version' => $version,
            'releasedAt' => preg_match('/ (\d{4}-\d{2}-\d{2}) \d{2}:\d{2}/', $versionOutput, $matches) === 1 ? $matches[1] : '',
            'isDownloaded' => $this->binaryProvider->isDownloaded(),
            'fullVersionOutput' => $versionOutput,
            'composerHome' => $this->composer->getComposerHome(),
            'projectPath' => Environment::getProjectPath(),
        ];
    }

    /**
     * Run composer diagnostics
     *
     * @return array{
     *     composerJson: bool,
     *     lockFile: bool,
     *     lockFresh: bool,
     *     platform: array<string, string>
     * }
     */
    public function getComposerDiagnostics(): array
    {
        $projectPath = Environment::getProjectPath();

        $diagnostics = [
            'composerJson' => file_exists($projectPath . '/composer.json'),
            'lockFile' => file_exists($projectPath . '/composer.lock'),
            'lockFresh' => false,
            'platform' => [],
        ];

        if ($diagnostics['lockFile']) {
            $diagnostics['lockFresh'] = $this->isLockFileFresh();
        }

        // Get platform info
        $cliResult = $this->composer->run(
            ['show', '--platform', '--format=json', '--no-interaction', '--no-ansi'],
            self::TIMEOUT
        );

        if ($cliResult->success) {
            $data = json_decode(trim($cliResult->output), true);
            if (is_array($data)) {
                foreach ($data['platform'] ?? [] as $pkg) {
                    $name = $pkg['name'] ?? '';
                    $version = $pkg['version'] ?? '';
                    if ($name !== '') {
                        $diagnostics['platform'][$name] = $version;
                    }
                }
            }
        }

        return $diagnostics;
    }

    /**
     * "composer validate" also fails for other problems in composer.json, so
     * only its lock file message counts.
     */
    private function isLockFileFresh(): bool
    {
        $cliResult = $this->composer->run(
            ['validate', '--no-check-publish', '--no-check-all', '--no-interaction', '--no-ansi'],
            self::TIMEOUT
        );
        if ($cliResult->success) {
            return true;
        }
        return $cliResult->exitCode === 2
            && !str_contains($cliResult->output . $cliResult->errorOutput, 'lock file is not up to date');
    }

    /**
     * Requirements of the installed packages that PHP on the command line does not meet
     *
     * @return list<array{name: string, version: string, isMissing: bool, constraint: string, source: string}>|null
     *         Null if the check itself failed
     */
    public function getUnmetPlatformRequirements(): ?array
    {
        // Exit code 1 or 2: requirements are not met, so only the JSON tells whether it worked.
        $result = $this->composer->run(
            ['check-platform-reqs', '--format=json', '--no-interaction', '--no-ansi'],
            self::TIMEOUT
        );
        $requirements = json_decode($result->output, true);
        if (!is_array($requirements)) {
            return null;
        }

        $unmet = [];
        foreach ($requirements as $requirement) {
            if (($requirement['status'] ?? 'success') === 'success') {
                continue;
            }
            $unmet[] = [
                'name' => (string)($requirement['name'] ?? ''),
                'version' => (string)($requirement['version'] ?? ''),
                'isMissing' => $requirement['status'] === 'missing',
                'constraint' => (string)($requirement['failed_requirement']['constraint'] ?? ''),
                'source' => (string)($requirement['failed_requirement']['source'] ?? ''),
            ];
        }
        return $unmet;
    }

    /**
     * Run "composer diagnose", which needs the network
     *
     * @return array{checks: list<array{name: string, status: 'ok'|'warning'|'error', details: string}>, output: string}
     * @throws ComposerCommandFailedException
     */
    public function diagnose(): array
    {
        // Exit code 1: warnings, 2: errors. Both are a result.
        $result = $this->composer->run(['diagnose', '--no-interaction', '--ansi'], self::TIMEOUT);
        $checks = $this->parseChecks(AnsiText::removeColors($result->output));
        if ($checks === []) {
            throw new ComposerCommandFailedException(
                sprintf('"composer diagnose" failed: %s', trim(AnsiText::removeColors($result->errorOutput))),
                1798318012
            );
        }

        return ['checks' => $checks, 'output' => trim(AnsiText::clean($result->output . "\n" . $result->errorOutput))];
    }

    /**
     * @return list<array{name: string, status: 'ok'|'warning'|'error', details: string}>
     */
    private function parseChecks(string $output): array
    {
        $checks = [];
        $details = [];
        foreach (explode("\n", $output) as $line) {
            $line = trim($line);
            if (preg_match('/^Checking (.+?): ?(OK|SKIP|WARNING|FAIL)?\b\s*(.*)$/', $line, $match) === 1) {
                $checks[] = [
                    'name' => $match[1],
                    'status' => match ($match[2]) {
                        'OK', 'SKIP' => 'ok',
                        'FAIL' => 'error',
                        default => 'warning',
                    },
                ];
                $details[] = [$match[3]];
            } elseif ($checks !== [] && $line !== '' && preg_match(self::INFORMATION, $line) !== 1) {
                $details[array_key_last($checks)][] = $line;
            }
        }

        return array_map(
            static fn(array $check, array $lines): array => [...$check, 'details' => trim(implode("\n", $lines))],
            $checks,
            $details
        );
    }
}

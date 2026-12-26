<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;

/**
 * Checks the Composer setup and the PHP of the server
 */
class DiagnosisService
{
    private const TIMEOUT = 120;
    /** Facts between the checks, which are no result of the check before */
    private const INFORMATION = '/^(Composer version|PHP version|PHP binary path|OpenSSL version|curl version|zip|Active plugins)\b/';

    public function __construct(
        private readonly ComposerService $composerService,
    ) {}

    /**
     * Requirements of the installed packages that PHP on the command line does not meet
     *
     * @return list<array{name: string, version: string, isMissing: bool, constraint: string, source: string}>|null
     *         Null if the check itself failed
     */
    public function getUnmetPlatformRequirements(): ?array
    {
        // Exit code 1 or 2: requirements are not met, so only the JSON tells whether it worked.
        $result = $this->composerService->runComposer(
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
        $result = $this->composerService->runComposer(['diagnose', '--no-interaction', '--no-ansi'], self::TIMEOUT);
        $checks = $this->parseChecks($result->output);
        if ($checks === []) {
            throw new ComposerCommandFailedException(
                sprintf('"composer diagnose" failed: %s', trim($result->errorOutput)),
                1798318012
            );
        }

        return ['checks' => $checks, 'output' => trim($result->output . "\n" . $result->errorOutput)];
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

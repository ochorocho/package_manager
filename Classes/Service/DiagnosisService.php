<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Cli\AnsiText;
use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Cli\PhpBinaryProvider;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Checks the Composer setup and the PHP of the server
 *
 * @phpstan-type Checks array{
 *     version: string,
 *     releasedAt: string,
 *     lockFresh: bool,
 *     platform: array<string, string>,
 *     unmetRequirements: list<array{name: string, version: string, isMissing: bool, constraint: string, source: string}>|null,
 * }
 */
class DiagnosisService
{
    private const TIMEOUT = 120;
    private const CACHE_TAG = 'composer_checks';
    private const LIFETIME = 900; // PHP extensions can change without a change of a file
    /** Facts between the checks, which are no result of the check before */
    private const INFORMATION = '/^(Composer version|PHP version|PHP binary path|OpenSSL version|curl version|zip|Active plugins)\b/';

    public function __construct(
        #[Autowire(service: 'cache.package_manager')]
        private readonly FrontendInterface $cache,
        private readonly ComposerRunner $composer,
        private readonly ComposerBinaryProvider $binaryProvider,
        private readonly PhpBinaryProvider $phpBinaryProvider,
    ) {}

    /**
     * What is known about Composer without running it
     *
     * @return array{
     *     binaryPath: string,
     *     resolutionMethod: string,
     *     isDownloaded: bool,
     *     composerHome: string,
     *     projectPath: string,
     *     composerJson: bool,
     *     lockFile: bool,
     * }
     */
    public function getComposerBinaryInfo(): array
    {
        return [
            'binaryPath' => $this->binaryProvider->getPath(),
            'resolutionMethod' => $this->binaryProvider->getResolutionMethod(),
            'isDownloaded' => $this->binaryProvider->isDownloaded(),
            'composerHome' => $this->composer->getComposerHome(),
            'projectPath' => Environment::getProjectPath(),
            'composerJson' => file_exists(Environment::getProjectPath() . '/composer.json'),
            'lockFile' => file_exists(Environment::getProjectPath() . '/composer.lock'),
        ];
    }

    /**
     * What only Composer knows. It takes seconds, so the result is cached.
     *
     * @return Checks
     */
    public function getComposerChecks(): array
    {
        $identifier = 'composer_checks_' . $this->getFingerprint();
        $cached = $this->cache->get($identifier);
        if (is_array($cached)) {
            /** @var Checks $cached */
            return $cached;
        }

        $checks = $this->runComposerChecks();
        $isComplete = $checks['version'] !== '' && $checks['platform'] !== [] && $checks['unmetRequirements'] !== null;
        if ($isComplete) {
            $this->cache->set($identifier, $checks, [self::CACHE_TAG], self::LIFETIME);
        }

        return $checks;
    }

    public function clearCache(): void
    {
        $this->cache->flushByTag(self::CACHE_TAG);
    }

    /**
     * @return Checks
     */
    private function runComposerChecks(): array
    {
        $options = ['--no-interaction', '--no-ansi'];
        $results = $this->composer->runAll([
            'version' => ['--version', ...$options],
            'lock' => ['validate', '--no-check-publish', '--no-check-all', ...$options],
            'platform' => ['show', '--platform', '--format=json', ...$options],
            'requirements' => ['check-platform-reqs', '--format=json', ...$options],
        ]);

        // "Composer version 2.7.1 2024-02-09 15:26:28"
        preg_match('/Composer version (\S+)(?:.* (\d{4}-\d{2}-\d{2}) \d{2}:\d{2})?/', $results['version']->output, $version);

        return [
            'version' => $version[1] ?? '',
            'releasedAt' => $version[2] ?? '',
            'lockFresh' => $this->isLockFileFresh($results['lock']),
            'platform' => $this->parsePlatform($results['platform']),
            'unmetRequirements' => $this->parseUnmetRequirements($results['requirements']),
        ];
    }

    /**
     * Changes if something changes that the checks depend on
     */
    private function getFingerprint(): string
    {
        $phpBinary = $this->phpBinaryProvider->get();
        $projectPath = Environment::getProjectPath();
        $parts = [$phpBinary->version];
        foreach ([
            $projectPath . '/composer.json',
            $projectPath . '/composer.lock',
            $projectPath . '/vendor/composer/installed.json',
            $this->binaryProvider->getPath(),
            (string)$phpBinary->path,
        ] as $file) {
            $parts[] = $file;
            $parts[] = is_file($file) ? filemtime($file) . '-' . filesize($file) : '';
        }

        return hash('sha256', implode('|', $parts));
    }

    /**
     * @return array<string, string> Package name => version
     */
    private function parsePlatform(CliResult $result): array
    {
        $data = $result->success ? json_decode($result->output, true) : null;
        $packages = is_array($data) ? $data['platform'] ?? [] : [];

        return array_column($packages, 'version', 'name');
    }

    /**
     * "composer validate" also fails for other problems in composer.json, so
     * only its lock file message counts.
     */
    private function isLockFileFresh(CliResult $result): bool
    {
        return $result->success
            || ($result->exitCode === 2 && !str_contains($result->output . $result->errorOutput, 'lock file is not up to date'));
    }

    /**
     * Requirements of the installed packages that PHP on the command line does not meet
     *
     * @return list<array{name: string, version: string, isMissing: bool, constraint: string, source: string}>|null
     *         Null if the check itself failed
     */
    private function parseUnmetRequirements(CliResult $result): ?array
    {
        // Exit code 1 or 2: requirements are not met, so only the JSON tells whether it worked.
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

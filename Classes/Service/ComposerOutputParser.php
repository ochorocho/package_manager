<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Cli\AnsiText;

/**
 * Extracts the changes, warnings and errors from Composer's text output, as
 * require, update and remove have no JSON format.
 */
final class ComposerOutputParser
{
    private const ACTIONS = ['installing', 'updating', 'downgrading', 'removing', 'bumping'];

    public function __construct(
        private readonly Labels $labels,
    ) {}

    /**
     * @return array{
     *     operations: list<array{action: string, package: string, version: string, newVersion?: string}>,
     *     warnings: list<string>,
     *     errors: list<string>,
     *     summary: string
     * }
     */
    public function parse(string $output, string $errorOutput, bool $success = true): array
    {
        // Composer writes nearly everything to stderr, including the operations.
        $combined = AnsiText::removeColors($output . "\n" . $errorOutput);

        $operations = $this->parseOperations($combined);
        $warnings = $this->parseWarnings($combined);
        $errors = $success ? [] : $this->parseErrors($combined);

        return [
            'operations' => $operations,
            'warnings' => $warnings,
            'errors' => $errors,
            'summary' => $this->summarize($operations, $errors, $success),
        ];
    }

    /**
     * @return list<array{action: string, package: string, version: string, newVersion?: string}>
     */
    private function parseOperations(string $output): array
    {
        preg_match_all(
            '/^\s*- (Installing|Upgrading|Updating|Removing|Downgrading) (\S+) \(([^)]+)\)/m',
            $output,
            $matches,
            PREG_SET_ORDER
        );

        $operations = [];
        foreach ($matches as [$line, $action, $package, $version]) {
            $action = $action === 'Upgrading' ? 'updating' : strtolower($action);
            $operation = ['action' => $action, 'package' => $package, 'version' => $version];
            if (str_contains($version, ' => ')) {
                [$operation['version'], $operation['newVersion']] = explode(' => ', $version, 2);
            }
            // Listed twice: for the lock file and for the vendor directory.
            $operations[$action . ' ' . $package . ' ' . $version] = $operation;
        }

        // Result of "composer bump": " - require.vendor/name: ^1.2"
        preg_match_all('/^ - require(?:-dev)?\.(\S+): (.+)$/m', $output, $matches, PREG_SET_ORDER);
        foreach ($matches as [$line, $package, $version]) {
            $operations['bumping ' . $package] = ['action' => 'bumping', 'package' => $package, 'version' => trim($version)];
        }

        return array_values($operations);
    }

    /**
     * @return list<string>
     */
    private function parseWarnings(string $output): array
    {
        preg_match_all('/^(?:Warning: (.+)|(Package \S+ is abandoned.*))$/mi', $output, $matches, PREG_SET_ORDER);
        $warnings = array_map(static fn(array $match): string => trim($match[2] ?? $match[1]), $matches);

        return array_values(array_unique($warnings));
    }

    /**
     * @return list<string>
     */
    private function parseErrors(string $output): array
    {
        $errors = [];

        if (preg_match('/Could not find (?:a (?:matching )?version of )?package ([^\s,]+?)[.,]?\s/', $output, $match) === 1) {
            $errors[] = $this->labels->get('composer.error.packageNotFound', $match[1]);
        }
        if (str_contains($output, 'Your requirements could not be resolved')) {
            $errors[] = $this->labels->get('composer.error.conflict');
            preg_match_all('/^    - (.+)$/m', $output, $problems);
            $errors = [...$errors, ...array_map('trim', $problems[1])];
        }
        array_push($errors, ...$this->parseUnmetPlatformRequirements($output));
        if (preg_match('/The "(--[\w-]+)" option does not exist/', $output, $match) === 1) {
            $errors[] = $this->labels->get('composer.error.unsupportedOption', $match[1]);
        }
        if (preg_match('/Authentication required|Could not authenticate against|Invalid credentials/i', $output) === 1) {
            $errors[] = $this->labels->get('composer.error.authentication');
        }
        if (preg_match('/Could not fetch|Failed to download|could not be downloaded/i', $output) === 1) {
            $errors[] = $this->labels->get('composer.error.network');
        }

        return array_values(array_unique($errors));
    }

    /**
     * Reasons why the PHP of the server does not fit. Composer breaks long lines
     * of this message, so it is read as a whole.
     *
     * @return list<string>
     */
    private function parseUnmetPlatformRequirements(string $output): array
    {
        if (preg_match('/has requirements incompatible with your PHP version.*?:\s+- (.+?)\n\s*(?:\n|$)/s', $output, $match) !== 1) {
            return [];
        }
        $reasons = explode(' - ', (string)preg_replace('/\s+/', ' ', trim($match[1])));

        return [$this->labels->get('composer.error.platform'), ...$reasons];
    }

    /**
     * @param list<array{action: string, package: string, version: string, newVersion?: string}> $operations
     * @param list<string> $errors
     */
    private function summarize(array $operations, array $errors, bool $success): string
    {
        if (!$success) {
            return $this->labels->get($errors === [] ? 'composer.summary.failed' : 'composer.summary.problem');
        }
        if ($operations === []) {
            return $this->labels->get('composer.summary.noChanges');
        }

        $counts = array_count_values(array_column($operations, 'action'));
        $parts = [];
        foreach (self::ACTIONS as $action) {
            if (isset($counts[$action])) {
                $parts[] = $this->labels->get('composer.summary.' . $action, $counts[$action]);
            }
        }
        return implode(', ', $parts);
    }
}

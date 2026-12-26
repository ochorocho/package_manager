<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

/**
 * Extracts the changes, warnings and errors from Composer's text output, as
 * require, update and remove have no JSON format.
 */
final class ComposerOutputParser
{
    private const SUMMARY_VERBS = [
        'installing' => 'install',
        'updating' => 'update',
        'downgrading' => 'downgrade',
        'removing' => 'remove',
    ];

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
        $combined = $output . "\n" . $errorOutput;

        $operations = $this->parseOperations($combined);
        $warnings = $this->parseWarnings($combined);
        $errors = $success ? [] : $this->parseErrors($combined);

        return [
            'operations' => $operations,
            'warnings' => $warnings,
            'errors' => $errors,
            'summary' => $this->summarize($operations, $warnings, $errors, $success),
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
            $errors[] = sprintf('Package "%s" was not found or has no version matching your constraints.', $match[1]);
        }
        if (str_contains($output, 'Your requirements could not be resolved')) {
            $errors[] = 'Dependency conflict: The package requirements cannot be satisfied with your current dependencies.';
            preg_match_all('/^    - (.+)$/m', $output, $problems);
            $errors = [...$errors, ...array_map('trim', $problems[1])];
        }
        if (preg_match('/Authentication required|Could not authenticate against|Invalid credentials/i', $output) === 1) {
            $errors[] = 'Authentication required: Add the credentials for this host in the Repositories tab.';
        }
        if (preg_match('/Could not fetch|Failed to download|could not be downloaded/i', $output) === 1) {
            $errors[] = 'Network error: Failed to download package. Please check your internet connection and try again.';
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param list<array{action: string, package: string, version: string, newVersion?: string}> $operations
     * @param list<string> $warnings
     * @param list<string> $errors
     */
    private function summarize(array $operations, array $warnings, array $errors, bool $success): string
    {
        if (!$success) {
            return $errors === []
                ? 'Composer failed. See the output for details.'
                : 'Composer reported a problem that prevents this operation.';
        }
        if ($operations === []) {
            return 'No changes required.';
        }

        $counts = array_count_values(array_column($operations, 'action'));
        $parts = [];
        foreach (self::SUMMARY_VERBS as $action => $verb) {
            if (isset($counts[$action])) {
                $parts[] = sprintf('%d to %s', $counts[$action], $verb);
            }
        }
        $summary = 'Packages: ' . implode(', ', $parts) . '.';
        if ($warnings !== []) {
            $summary .= sprintf(' (%d warning%s)', count($warnings), count($warnings) > 1 ? 's' : '');
        }
        return $summary;
    }
}

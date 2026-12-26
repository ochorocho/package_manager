<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

/**
 * Turns the text output of Composer into data for the preview
 */
class ComposerOutputParser
{
    /**
     * Parse composer output to extract structured information for UI display
     *
     * There is no JSON output for require, update and remove. Composer writes
     * the package changes to stderr.
     *
     * @return array{
     *     operations: list<array{action: string, package: string, version: string, newVersion?: string}>,
     *     warnings: list<string>,
     *     errors: list<string>,
     *     summary: string
     * }
     */
    public function parse(string $output, string $errorOutput, bool $success = true): array
    {
        $result = [
            'operations' => [],
            'warnings' => [],
            'errors' => [],
            'summary' => '',
        ];

        $combinedOutput = $output . "\n" . $errorOutput;
        $result['operations'] = $this->parseOperations($combinedOutput);

        // Extract warnings from output
        preg_match_all('/^(?:Warning|warning): (.+)$/m', $combinedOutput, $warnings);
        $result['warnings'] = $warnings[1];

        // Parse common error patterns into user-friendly messages
        if (preg_match('/Could not find (a version of )?package ([^\s]+) matching/', $combinedOutput, $m)) {
            $result['errors'][] = sprintf(
                'Package "%s" was not found or has no version matching your constraints.',
                $m[2]
            );
        }

        if (preg_match('/Package ([^\s]+) is not installed/', $combinedOutput, $m)) {
            $result['errors'][] = sprintf('Package "%s" is not currently installed.', $m[1]);
        }

        if (preg_match('/requires ([^\s]+) ([^\s]+) but ([^\s]+) is installed/', $combinedOutput, $m)) {
            $result['errors'][] = sprintf(
                'Version conflict: requires %s %s, but %s is installed.',
                $m[1],
                $m[2],
                $m[3]
            );
        }

        if (str_contains($combinedOutput, 'Your requirements could not be resolved')) {
            $result['errors'][] = 'Dependency conflict: The package requirements cannot be satisfied with your current dependencies.';
        }

        if (str_contains($combinedOutput, 'minimum-stability')) {
            $result['errors'][] = 'Stability issue: The package requires a different stability level (e.g., dev, alpha, beta) than your project allows.';
        }

        if (preg_match('/requires php ([^\s]+) but your php version \(([^)]+)\)/', $combinedOutput, $m)) {
            $result['errors'][] = sprintf(
                'PHP version mismatch: Package requires PHP %s, but you have PHP %s.',
                $m[1],
                $m[2]
            );
        }

        if (str_contains($combinedOutput, 'Authentication required')) {
            $result['errors'][] = 'Authentication required: This package requires authentication. Please configure your Composer auth.json.';
        }

        if (str_contains($combinedOutput, 'Could not fetch') || str_contains($combinedOutput, 'Failed to download')) {
            $result['errors'][] = 'Network error: Failed to download package. Please check your internet connection and try again.';
        }

        if (preg_match_all('/found ([^\s\[]+)\[[^\]]*\] but these were not loaded, because they are affected by security advisories/', $combinedOutput, $m) > 0) {
            $result['errors'][] = sprintf(
                'Security: Composer refuses versions with known vulnerabilities. No other version of %s matches the requirements.',
                implode(', ', array_unique($m[1]))
            );
        }

        if (!$success && $result['errors'] === []) {
            $message = trim($errorOutput) !== '' ? trim($errorOutput) : trim($output);
            $result['errors'][] = $message !== '' ? mb_substr($message, 0, 1000) : 'Composer failed without a message.';
        }

        // Generate summary
        $opCount = count($result['operations']);
        $warningCount = count($result['warnings']);
        $errorCount = count($result['errors']);

        if ($errorCount > 0) {
            $result['summary'] = sprintf('%d issue(s) found that prevent this operation.', $errorCount);
        } elseif ($opCount > 0) {
            $actions = array_count_values(array_column($result['operations'], 'action'));
            $parts = [];
            foreach (['installing' => 'install', 'upgrading' => 'update', 'removing' => 'remove', 'downgrading' => 'downgrade'] as $action => $verb) {
                if (isset($actions[$action])) {
                    $parts[] = sprintf('%d to %s', $actions[$action], $verb);
                }
            }
            $result['summary'] = 'Packages: ' . implode(', ', $parts) . '.';
            if ($warningCount > 0) {
                $result['summary'] .= sprintf(' (%d warning%s)', $warningCount, $warningCount > 1 ? 's' : '');
            }
        } else {
            $result['summary'] = 'No changes required.';
        }

        return $result;
    }

    /**
     * Matches lines like "- Upgrading vendor/package (v1.0.0 => v2.0.0)"
     *
     * Composer can list a package twice, for the lock file and for the
     * installation. "Locking" is skipped, the installation follows.
     *
     * @return list<array{action: string, package: string, version: string, newVersion?: string}>
     */
    private function parseOperations(string $output): array
    {
        preg_match_all(
            '/^\s*- (Installing|Upgrading|Removing|Downgrading) (\S+) \(([^)]+)\)/m',
            $output,
            $matches,
            PREG_SET_ORDER
        );

        $operations = [];
        foreach ($matches as [, $action, $package, $version]) {
            $operation = ['action' => strtolower($action), 'package' => $package, 'version' => $version];
            if (str_contains($version, ' => ')) {
                [$operation['version'], $operation['newVersion']] = explode(' => ', $version, 2);
            }
            $operations[$package] = $operation;
        }

        return array_values($operations);
    }
}

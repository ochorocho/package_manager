<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\File\JsonFile;

/**
 * Service for managing composer repositories and authentication
 *
 * Uses `composer config` commands for repository management. Credentials are
 * written to auth.json of the project directly: arguments of a command are
 * visible to every user of the server while it runs.
 */
class RepositoryService
{
    private const COMMAND_TIMEOUT = 30;

    /**
     * Fields of each type in auth.json. A single one is stored as plain
     * value, custom headers as a list of "Name: value".
     */
    private const AUTH_FIELDS = [
        'http-basic' => ['username', 'password'],
        'bearer' => ['token'],
        'github-oauth' => ['token'],
        'gitlab-token' => ['token'],
        'gitlab-oauth' => ['token'],
        'bitbucket-oauth' => ['consumer-key', 'consumer-secret'],
        'forgejo-token' => ['username', 'token'],
        'custom-headers' => ['headers'],
    ];

    public function __construct(
        private readonly ComposerService $composerService,
        private readonly Labels $labels,
    ) {}

    /**
     * List configured repositories from composer.json
     *
     * @return list<array{name: string, type: string, url: string}>
     */
    public function listRepositories(): array
    {
        $repos = [];
        foreach ((array)(JsonFile::inProject('composer.json')->read()['repositories'] ?? []) as $key => $repo) {
            // Entries without type only disable a repository: {"packagist.org": false}
            if (!is_array($repo) || !isset($repo['type'])) {
                continue;
            }
            $repos[] = [
                'name' => $this->getRepositoryName($key, $repo),
                'type' => $repo['type'],
                'url' => $repo['url'] ?? '',
            ];
        }

        return $repos;
    }

    /**
     * Whether the project uses packagist.org. It can be disabled or replaced by
     * another repository of that name ("packagist" is the old one).
     */
    public function isPackagistEnabled(): bool
    {
        $isEnabled = true;
        foreach ((array)(JsonFile::inProject('composer.json')->read()['repositories'] ?? []) as $key => $repository) {
            if (is_array($repository) && preg_match('#^https?://([a-z0-9.-]+\.)?packagist\.org(/|$)#i', (string)($repository['url'] ?? '')) === 1) {
                return true;
            }
            foreach (['packagist.org', 'packagist'] as $name) {
                if ($key === $name || (is_array($repository) && (($repository[$name] ?? null) === false || ($repository['name'] ?? null) === $name))) {
                    $isEnabled = false;
                }
            }
        }

        return $isEnabled;
    }

    /**
     * Add a repository to composer.json
     *
     * Uses: composer config repositories.<name> <type> <url>
     */
    public function addRepository(string $name, string $type, string $url): ComposerResult
    {
        $cliResult = $this->composerService->runComposer(
            ['config', '--no-interaction', '--no-ansi', '--', 'repositories.' . $name, $type, $url],
            self::COMMAND_TIMEOUT
        );

        return new ComposerResult(
            success: $cliResult->success,
            output: $cliResult->output,
            errorOutput: $cliResult->errorOutput,
            exitCode: $cliResult->exitCode,
            isDryRun: false,
            command: 'composer config repositories.' . $name . ' ' . $type . ' ' . $url,
        );
    }

    /**
     * Remove a repository from composer.json
     *
     * Older Composer versions can't remove entries of the list notation, and
     * newer ones report success even if they did not find the repository.
     * So the result is checked, and the entry removed here if it is still there.
     */
    public function removeRepository(string $name): ComposerResult
    {
        $before = $this->listRepositories();
        if (!in_array($name, array_column($before, 'name'), true)) {
            return $this->failure($this->labels->get('error.repositoryNotFound', $name));
        }
        $cliResult = $this->composerService->runComposer(
            ['config', '--unset', '--no-interaction', '--no-ansi', '--', 'repositories.' . $name],
            self::COMMAND_TIMEOUT
        );
        $isRemoved = $this->listRepositories() !== $before;
        $errorOutput = $cliResult->errorOutput;

        if (!$isRemoved) {
            try {
                $this->removeRepositoryFromComposerJson($name);
                $isRemoved = true;
                $errorOutput = '';
            } catch (\RuntimeException $e) {
                $errorOutput = $e->getMessage();
            }
        }

        return new ComposerResult(
            success: $isRemoved,
            output: $cliResult->output,
            errorOutput: $errorOutput,
            exitCode: $isRemoved ? 0 : 1,
            isDryRun: false,
            command: 'composer config --unset repositories.' . $name,
        );
    }

    private function removeRepositoryFromComposerJson(string $name): void
    {
        JsonFile::inProject('composer.json')->change(function (\stdClass $data) use ($name): void {
            $isList = is_array($data->repositories);
            $repositories = array_filter(
                (array)$data->repositories,
                fn(mixed $repository, int|string $key): bool => !$repository instanceof \stdClass
                    || $this->getRepositoryName($key, (array)$repository) !== $name,
                ARRAY_FILTER_USE_BOTH
            );
            $data->repositories = $isList ? array_values($repositories) : (object)$repositories;
        });
    }

    /**
     * Composer keys repositories by name ({"my-repo": {...}}) or lists them
     * with a "name" field ([{"name": "my-repo", ...}]).
     *
     * @param array<mixed> $repository
     */
    private function getRepositoryName(int|string $key, array $repository): string
    {
        return is_int($key) && is_string($repository['name'] ?? null) ? $repository['name'] : (string)$key;
    }

    /**
     * List configured authentication entries
     *
     * Reads auth.json from project root. NEVER returns actual credentials,
     * only whether auth is configured for each host.
     *
     * @return list<array{host: string, type: string}>
     */
    public function listAuth(): array
    {
        $data = JsonFile::inProject('auth.json')->read();
        $authEntries = [];

        foreach (array_keys(self::AUTH_FIELDS) as $key) {
            if (isset($data[$key]) && is_array($data[$key])) {
                foreach (array_keys($data[$key]) as $host) {
                    $authEntries[] = [
                        'host' => (string)$host,
                        'type' => $key,
                    ];
                }
            }
        }

        return $authEntries;
    }

    /**
     * Set authentication for a host
     *
     * @param array<string, mixed> $credentials Key-value pairs depending on auth type
     */
    public function setAuth(string $type, string $host, #[\SensitiveParameter] array $credentials): ComposerResult
    {
        if (!isset(self::AUTH_FIELDS[$type])) {
            return $this->failure($this->labels->get('error.authType', implode(', ', array_keys(self::AUTH_FIELDS))));
        }
        $value = $type === 'custom-headers'
            ? $this->getHeaderLines($credentials['headers'] ?? null)
            : $this->getCredentialFields(self::AUTH_FIELDS[$type], $credentials);
        if ($value === []) {
            return $this->failure($this->labels->get('error.credentialsIncomplete'));
        }

        return $this->changeAuth(static function (\stdClass $auth) use ($type, $host, $value): void {
            $entries = (object)($auth->{$type} ?? []);
            $entries->{$host} = count($value) === 1 && $type !== 'custom-headers' ? reset($value) : $value;
            $auth->{$type} = $entries;
        });
    }

    /**
     * Remove authentication for a host
     */
    public function removeAuth(string $type, string $host): ComposerResult
    {
        $entry = ['host' => $host, 'type' => $type];
        if (!in_array($entry, $this->listAuth(), true)) {
            return $this->failure($this->labels->get('error.authNotFound', $host));
        }

        return $this->changeAuth(static function (\stdClass $auth) use ($type, $host): void {
            $entries = (object)$auth->{$type};
            unset($entries->{$host});
            if ((array)$entries === []) {
                unset($auth->{$type});
            }
        });
    }

    /**
     * @param list<string> $fields
     * @param array<string, mixed> $credentials
     * @return array<string, string> Empty if a field is missing
     */
    private function getCredentialFields(array $fields, #[\SensitiveParameter] array $credentials): array
    {
        $values = [];
        foreach ($fields as $field) {
            $value = $credentials[$field] ?? null;
            if (!is_string($value) || $value === '') {
                return [];
            }
            $values[$field] = $value;
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    private function getHeaderLines(#[\SensitiveParameter] mixed $headers): array
    {
        $lines = [];
        foreach (is_array($headers) ? $headers : [] as $header) {
            $name = is_string($header['name'] ?? null) ? trim($header['name']) : '';
            $value = is_string($header['value'] ?? null) ? $header['value'] : '';
            // A line break would add another header.
            if ($name !== '' && preg_match('/[\r\n]/', $name . $value) !== 1) {
                $lines[] = $name . ': ' . $value;
            }
        }

        return $lines;
    }

    /**
     * @param callable(\stdClass): void $change
     */
    private function changeAuth(callable $change): ComposerResult
    {
        try {
            JsonFile::inProject('auth.json')->change($change);
        } catch (\RuntimeException $e) {
            return $this->failure($e->getMessage());
        }

        return new ComposerResult(success: true, output: '', errorOutput: '', exitCode: 0, isDryRun: false);
    }

    private function failure(string $message): ComposerResult
    {
        return new ComposerResult(success: false, output: '', errorOutput: $message, exitCode: 1, isDryRun: false);
    }

    /**
     * Get HTTP auth headers for a URL based on auth.json configuration.
     *
     * Only for HTTPS, and only for the exact host and port the credentials are
     * stored for, as Composer does. Never expose the result to the frontend.
     *
     * @return array<string, string> HTTP headers for authentication
     */
    public function getAuthHeadersForUrl(string $url): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])) {
            return [];
        }
        $host = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');

        $data = JsonFile::inProject('auth.json')->read();

        if (isset($data['http-basic'][$host]) && is_array($data['http-basic'][$host])) {
            $username = (string)($data['http-basic'][$host]['username'] ?? '');
            $password = (string)($data['http-basic'][$host]['password'] ?? '');
            return ['Authorization' => 'Basic ' . base64_encode($username . ':' . $password)];
        }

        if (isset($data['bearer'][$host]) && is_string($data['bearer'][$host])) {
            return ['Authorization' => 'Bearer ' . $data['bearer'][$host]];
        }

        if (isset($data['gitlab-token'][$host]) && is_string($data['gitlab-token'][$host])) {
            return ['PRIVATE-TOKEN' => $data['gitlab-token'][$host]];
        }

        if (isset($data['gitlab-oauth'][$host]) && is_string($data['gitlab-oauth'][$host])) {
            return ['Authorization' => 'Bearer ' . $data['gitlab-oauth'][$host]];
        }

        if (isset($data['github-oauth'][$host]) && is_string($data['github-oauth'][$host])) {
            return ['Authorization' => 'token ' . $data['github-oauth'][$host]];
        }

        return [];
    }
}

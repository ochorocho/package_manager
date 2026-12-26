<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\File\JsonFile;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Service for managing composer repositories and authentication
 *
 * Uses `composer config` commands for repository management.
 * Auth is stored per-project in auth.json at the project root.
 */
class RepositoryService
{
    private const COMMAND_TIMEOUT = 30;

    private const AUTH_TYPES = [
        'http-basic',
        'bearer',
        'github-oauth',
        'gitlab-token',
        'gitlab-oauth',
        'bitbucket-oauth',
        'forgejo-token',
        'custom-headers',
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
            if (!is_array($repo)) {
                continue;
            }
            $repos[] = [
                'name' => $this->getRepositoryName($key, $repo),
                'type' => $repo['type'] ?? 'unknown',
                'url' => $repo['url'] ?? '',
            ];
        }

        return $repos;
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
        $cliResult = $this->composerService->runComposer(
            ['config', '--unset', '--no-interaction', '--no-ansi', '--', 'repositories.' . $name],
            self::COMMAND_TIMEOUT
        );
        $isRemoved = $this->listRepositories() !== $before;
        $errorOutput = $cliResult->errorOutput;

        if (!$isRemoved) {
            try {
                $isRemoved = $this->removeRepositoryFromComposerJson($name);
                $errorOutput = $isRemoved ? '' : $this->labels->get('error.repositoryNotFound', $name);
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

    private function removeRepositoryFromComposerJson(string $name): bool
    {
        if (!in_array($name, array_column($this->listRepositories(), 'name'), true)) {
            return false;
        }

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

        return true;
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
        $authJsonPath = Environment::getProjectPath() . '/auth.json';
        if (!file_exists($authJsonPath)) {
            return [];
        }

        $content = file_get_contents($authJsonPath);
        if ($content === false) {
            return [];
        }

        $data = json_decode($content, true);
        if (!is_array($data)) {
            return [];
        }

        $authEntries = [];

        foreach (self::AUTH_TYPES as $key) {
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
     * Uses: composer config <auth-type>.<host> <credentials...>
     * Stored in auth.json in the project root.
     *
     * @param array<string, mixed> $credentials Key-value pairs depending on auth type
     */
    public function setAuth(string $type, string $host, array $credentials): ComposerResult
    {
        // "--": a password may start with a dash and is not an option.
        $args = ['config', '--no-interaction', '--no-ansi', '--'];

        switch ($type) {
            case 'http-basic':
                $args[] = 'http-basic.' . $host;
                $args[] = $credentials['username'] ?? '';
                $args[] = $credentials['password'] ?? '';
                break;
            case 'bearer':
                $args[] = 'bearer.' . $host;
                $args[] = $credentials['token'] ?? '';
                break;
            case 'github-oauth':
                $args[] = 'github-oauth.' . $host;
                $args[] = $credentials['token'] ?? '';
                break;
            case 'gitlab-token':
                $args[] = 'gitlab-token.' . $host;
                $args[] = $credentials['token'] ?? '';
                break;
            case 'gitlab-oauth':
                $args[] = 'gitlab-oauth.' . $host;
                $args[] = $credentials['token'] ?? '';
                break;
            case 'bitbucket-oauth':
                $args[] = 'bitbucket-oauth.' . $host;
                $args[] = $credentials['consumer-key'] ?? '';
                $args[] = $credentials['consumer-secret'] ?? '';
                break;
            case 'forgejo-token':
                $args[] = 'forgejo-token.' . $host;
                $args[] = $credentials['username'] ?? '';
                $args[] = $credentials['token'] ?? '';
                break;
            case 'custom-headers':
                $args[] = 'custom-headers.' . $host;
                $headers = $credentials['headers'] ?? [];
                if (is_array($headers)) {
                    foreach ($headers as $header) {
                        if (!is_array($header)) {
                            continue;
                        }
                        $name = trim((string)($header['name'] ?? ''));
                        $value = (string)($header['value'] ?? '');
                        if ($name !== '') {
                            $args[] = $name . ': ' . $value;
                        }
                    }
                }
                break;
            default:
                return new ComposerResult(
                    success: false,
                    output: '',
                    errorOutput: 'Unknown auth type: ' . $type,
                    exitCode: 1,
                    isDryRun: false,
                );
        }

        // Build display command — mask credentials
        $displayCommand = 'composer config ' . $type . '.' . $host . ' ***';

        $cliResult = $this->composerService->runComposer(
            $args,
            self::COMMAND_TIMEOUT
        );

        return new ComposerResult(
            success: $cliResult->success,
            output: $cliResult->output,
            errorOutput: $cliResult->errorOutput,
            exitCode: $cliResult->exitCode,
            isDryRun: false,
            command: $displayCommand,
        );
    }

    /**
     * Remove authentication for a host
     */
    public function removeAuth(string $type, string $host): ComposerResult
    {
        if (!in_array($type, self::AUTH_TYPES, true)) {
            return new ComposerResult(
                success: false,
                output: '',
                errorOutput: 'Unknown auth type: ' . $type,
                exitCode: 1,
                isDryRun: false,
            );
        }

        $cliResult = $this->composerService->runComposer(
            ['config', '--unset', '--no-interaction', '--no-ansi', '--', $type . '.' . $host],
            self::COMMAND_TIMEOUT
        );

        return new ComposerResult(
            success: $cliResult->success,
            output: $cliResult->output,
            errorOutput: $cliResult->errorOutput,
            exitCode: $cliResult->exitCode,
            isDryRun: false,
            command: 'composer config --unset ' . $type . '.' . $host,
        );
    }

    /**
     * Get HTTP auth headers for a URL based on auth.json configuration.
     *
     * Reads the project-level auth.json and returns appropriate HTTP headers
     * for the URL's host. For internal use — never expose raw credentials to frontend.
     *
     * @return array<string, string> HTTP headers for authentication
     */
    public function getAuthHeadersForUrl(string $url): array
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return [];
        }

        $authJsonPath = Environment::getProjectPath() . '/auth.json';
        if (!file_exists($authJsonPath)) {
            return [];
        }

        $content = file_get_contents($authJsonPath);
        if ($content === false) {
            return [];
        }

        $data = json_decode($content, true);
        if (!is_array($data)) {
            return [];
        }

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

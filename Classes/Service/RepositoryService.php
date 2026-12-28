<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\AuthType;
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

    public function __construct(
        private readonly ComposerRunner $composer,
        private readonly Labels $labels,
    ) {}

    /**
     * List configured repositories from composer.json. The name identifies the
     * repository, the label is what users see. The other options limit which
     * packages Composer takes from it.
     *
     * @return list<array{name: string, label: string, type: string, url: string, canonical: bool, only: list<string>, exclude: list<string>}>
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
                'label' => $this->getRepositoryLabel($key, $repo),
                'type' => $repo['type'],
                'url' => $repo['url'] ?? '',
                'canonical' => ($repo['canonical'] ?? true) !== false,
                'only' => array_values(array_filter((array)($repo['only'] ?? []), is_string(...))),
                'exclude' => array_values(array_filter((array)($repo['exclude'] ?? []), is_string(...))),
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
            if (is_array($repository) && self::isPackagist((string)($repository['url'] ?? ''))) {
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

    public static function isPackagist(string $url): bool
    {
        return preg_match('#^https?://([a-z0-9.-]+\.)?packagist\.org(/|$)#i', $url) === 1;
    }

    /**
     * Add a repository to composer.json
     *
     * Uses: composer config repositories.<name> <type> <url>
     */
    public function addRepository(string $name, string $type, string $url): ComposerResult
    {
        $cliResult = $this->composer->run(
            ['config', '--no-interaction', '--no-ansi', '--', 'repositories.' . $name, $type, $url],
            self::COMMAND_TIMEOUT
        );

        return ComposerResult::fromCliResult($cliResult, 'composer config repositories.' . $name . ' ' . $type . ' ' . $url);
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
            return ComposerResult::failure($this->labels->get('error.repositoryNotFound', $name));
        }
        $cliResult = $this->composer->run(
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
     * Repositories don't need a name in composer.json. Those are shown with their
     * URL or path, without credentials, instead of their position in the list.
     *
     * @param array<mixed> $repository
     */
    private function getRepositoryLabel(int|string $key, array $repository): string
    {
        $name = is_int($key) ? $repository['name'] ?? '' : $key;
        if (is_string($name) && $name !== '') {
            return $name;
        }
        $url = (string)preg_replace('#^[a-z+]+://([^/@]*@)?#i', '', (string)($repository['url'] ?? ''));

        return $url !== '' ? $url : (string)$repository['type'];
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
        $entries = [];
        foreach (AuthType::cases() as $type) {
            foreach (array_keys((array)($data[$type->value] ?? [])) as $host) {
                $entries[] = ['host' => (string)$host, 'type' => $type->value];
            }
        }

        return $entries;
    }

    /**
     * Stored credentials, null if there are none. Never expose the result to the frontend.
     */
    public function getAuthEntry(AuthType $type, string $host): mixed
    {
        return JsonFile::inProject('auth.json')->read()[$type->value][$host] ?? null;
    }

    /**
     * Set authentication for a host
     *
     * @param array<string, mixed> $credentials Key-value pairs depending on auth type
     */
    public function setAuth(string $type, string $host, #[\SensitiveParameter] array $credentials): ComposerResult
    {
        $authType = AuthType::tryFrom($type);
        if ($authType === null) {
            return ComposerResult::failure($this->labels->get('error.authType', implode(', ', array_column(AuthType::cases(), 'value'))));
        }
        $entry = $authType->createEntry($credentials);
        if ($entry === null) {
            return ComposerResult::failure($this->labels->get('error.credentialsIncomplete'));
        }

        return $this->changeAuth(static function (\stdClass $auth) use ($type, $host, $entry): void {
            $entries = (object)($auth->{$type} ?? []);
            $entries->{$host} = $entry;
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
            return ComposerResult::failure($this->labels->get('error.authNotFound', $host));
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
     * @param callable(\stdClass): void $change
     */
    private function changeAuth(callable $change): ComposerResult
    {
        try {
            JsonFile::inProject('auth.json')->change($change);
        } catch (\RuntimeException $e) {
            return ComposerResult::failure($e->getMessage());
        }

        return new ComposerResult(success: true, output: '', errorOutput: '', exitCode: 0, isDryRun: false);
    }

    /**
     * Get HTTP auth headers for a URL based on auth.json configuration.
     *
     * Only for HTTPS, and only for the exact host and port the credentials are
     * stored for, as Composer does. Never expose the result to the frontend.
     *
     * @param bool $isGit Whether Git answers, not an API or a Composer repository
     * @return array<string, string> HTTP headers for authentication
     */
    public function getAuthHeadersForUrl(string $url, bool $isGit = false): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || !isset($parts['host'])) {
            return [];
        }
        $host = strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');

        $data = JsonFile::inProject('auth.json')->read();

        foreach (AuthType::cases() as $type) {
            $entry = $data[$type->value][$host] ?? null;
            $headers = $isGit ? $type->createGitHeaders($entry) : $type->createHttpHeaders($entry);
            if ($headers !== []) {
                return $headers;
            }
        }

        return [];
    }
}

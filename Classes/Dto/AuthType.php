<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Dto;

/**
 * Types of credentials in auth.json
 *
 * @see https://getcomposer.org/doc/articles/authentication-for-private-packages.md
 */
enum AuthType: string
{
    case HttpBasic = 'http-basic';
    case Bearer = 'bearer';
    case GithubOauth = 'github-oauth';
    case GitlabOauth = 'gitlab-oauth';
    case GitlabToken = 'gitlab-token';
    case BitbucketOauth = 'bitbucket-oauth';
    case ForgejoToken = 'forgejo-token';
    case CustomHeaders = 'custom-headers';

    /**
     * Definition of the form. The labels are "auth.type.<value>" and "auth.field.<key>".
     *
     * @return array{value: string, defaultHost: string, fields: list<array{key: string, isSecret: bool}>, hasHeaders: bool}
     */
    public function toArray(): array
    {
        return [
            'value' => $this->value,
            'defaultHost' => match ($this) {
                self::GithubOauth => 'github.com',
                self::GitlabOauth, self::GitlabToken => 'gitlab.com',
                self::BitbucketOauth => 'bitbucket.org',
                default => '',
            },
            'fields' => array_map(
                static fn(string $key): array => ['key' => $key, 'isSecret' => !in_array($key, ['username', 'consumer-key'], true)],
                $this->getFields()
            ),
            'hasHeaders' => $this === self::CustomHeaders,
        ];
    }

    /**
     * Value for auth.json: a single field is stored without its name, headers as "Name: value"
     *
     * @param array<string, mixed> $credentials
     * @return string|array<string>|null Null if something is missing
     */
    public function createEntry(#[\SensitiveParameter] array $credentials): string|array|null
    {
        if ($this === self::CustomHeaders) {
            $lines = $this->createHeaderLines($credentials['headers'] ?? null);
            return $lines === [] ? null : $lines;
        }

        $values = [];
        foreach ($this->getFields() as $field) {
            $value = $credentials[$field] ?? null;
            if (!is_string($value) || $value === '') {
                return null;
            }
            $values[$field] = $value;
        }

        return count($values) === 1 ? reset($values) : $values;
    }

    /**
     * HTTP headers of a request to a Composer repository, empty if this type is not used there
     *
     * @param mixed $entry Value from auth.json
     * @return array<string, string>
     */
    public function createHttpHeaders(#[\SensitiveParameter] mixed $entry): array
    {
        if ($this === self::HttpBasic && is_array($entry)) {
            return ['Authorization' => 'Basic ' . base64_encode(($entry['username'] ?? '') . ':' . ($entry['password'] ?? ''))];
        }
        if (!is_string($entry)) {
            return [];
        }

        return match ($this) {
            self::Bearer, self::GitlabOauth => ['Authorization' => 'Bearer ' . $entry],
            self::GithubOauth => ['Authorization' => 'token ' . $entry],
            self::GitlabToken => ['PRIVATE-TOKEN' => $entry],
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    private function getFields(): array
    {
        return match ($this) {
            self::HttpBasic => ['username', 'password'],
            self::Bearer, self::GithubOauth, self::GitlabOauth, self::GitlabToken => ['token'],
            self::BitbucketOauth => ['consumer-key', 'consumer-secret'],
            self::ForgejoToken => ['username', 'token'],
            self::CustomHeaders => [],
        };
    }

    /**
     * @return list<string>
     */
    private function createHeaderLines(#[\SensitiveParameter] mixed $headers): array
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
}

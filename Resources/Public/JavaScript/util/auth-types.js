/**
 * Authentication type definitions for the composer auth.json modal.
 *
 * Mirrors the auth strategies documented at
 *   https://getcomposer.org/doc/articles/authentication-for-private-packages.md
 *
 * Each entry describes how to render the credential form for that type
 * and which keys the backend `RepositoryService::setAuth()` expects. The
 * labels are `auth.type.<value>` and `auth.field.<key>`.
 */
export const AUTH_TYPES = Object.freeze([
    {
        value: 'http-basic',
        defaultHost: '',
        hostPlaceholder: 'repo.example.org',
        fields: [
            { key: 'username', type: 'text' },
            { key: 'password', type: 'password' },
        ],
    },
    {
        value: 'bearer',
        defaultHost: '',
        hostPlaceholder: 'repo.example.org',
        fields: [{ key: 'token', type: 'password' }],
    },
    {
        value: 'github-oauth',
        defaultHost: 'github.com',
        hostPlaceholder: 'github.com',
        fields: [{ key: 'token', type: 'password' }],
    },
    {
        value: 'gitlab-oauth',
        defaultHost: 'gitlab.com',
        hostPlaceholder: 'gitlab.com',
        fields: [{ key: 'token', type: 'password' }],
    },
    {
        value: 'gitlab-token',
        defaultHost: 'gitlab.com',
        hostPlaceholder: 'gitlab.com',
        fields: [{ key: 'token', type: 'password' }],
    },
    {
        value: 'bitbucket-oauth',
        defaultHost: 'bitbucket.org',
        hostPlaceholder: 'bitbucket.org',
        fields: [
            { key: 'consumer-key', type: 'text' },
            { key: 'consumer-secret', type: 'password' },
        ],
    },
    {
        value: 'forgejo-token',
        defaultHost: '',
        hostPlaceholder: 'forgejo.example.org',
        fields: [
            { key: 'username', type: 'text' },
            { key: 'token', type: 'password' },
        ],
    },
    {
        value: 'custom-headers',
        defaultHost: '',
        hostPlaceholder: 'repo.example.org',
        multiRow: true,
        rowFields: [
            { key: 'name', type: 'text', placeholder: 'API-TOKEN' },
            { key: 'value', type: 'password' },
        ],
        fields: [],
    },
]);

export function findAuthType(value) {
    return AUTH_TYPES.find((t) => t.value === value);
}

export const AUTH_TYPE_DEFAULT_HOSTS = Object.freeze(
    AUTH_TYPES.map((t) => t.defaultHost).filter((h) => h !== '')
);

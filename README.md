# TYPO3 Package Manager

A TYPO3 backend module to search, install, update and remove Composer packages.
It works on Composer-based installations and replaces `typo3/cms-extensionmanager`.

## Requirements

- TYPO3 14, installed with Composer
- PHP 8.2 or newer
- A PHP CLI (or CGI) binary with the same version as the PHP of the backend
- PHP is allowed to start processes (`proc_open`) and can write to `composer.json`, `composer.lock` and `vendor/`

Composer itself is optional: if there is none, `composer.phar` is downloaded
from getcomposer.org and its checksum is verified.

## Installation

```bash
composer require ochorocho/package-manager
vendor/bin/typo3 extension:setup
```

The module is at **System > Package Manager**. Only system maintainers can open
it, after entering their password again.

## Settings

**System > Settings > Extension Configuration > package_manager**

| Setting | Description |
|---|---|
| `protectedPackages` | Comma-separated packages that can't be removed, in addition to the TYPO3 packages that are always protected |
| `phpBinary` | Absolute path to the PHP binary for Composer and the TYPO3 CLI. Leave it empty to detect the one that matches the backend |

## How changes are made

1. Composer runs with `--dry-run`, and the module shows what would change.
2. After the confirmation, Composer runs without it.
3. `extension:setup` runs after an installation or update, and `cache:flush` after every change.

If step 3 fails, the packages stay changed. The module shows the error and the
commands to run again.

Only one operation can run at a time. An operation continues on the server if
the browser is closed or a proxy stops waiting. Composer is stopped after five
minutes.

## Development

```bash
ddev start                              # TYPO3 in Build/, login: admin / Password.1
ddev exec composer ci:php:stan
ddev exec composer ci:php:cs            # fix with fix:php:cs
ddev exec composer ci:php:unit
ddev exec composer ci:php:functional
ddev playwright test
```

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).

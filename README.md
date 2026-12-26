# Package Manager

A TYPO3 backend module to search, install, update and remove Composer packages.
It also manages the Composer repositories of the project and their credentials.

## Requirements

- TYPO3 v14 in Composer mode
- PHP 8.2 or newer, with a PHP CLI or CGI binary of the same version as the web server's PHP
- Write access for the web server user to `composer.json`, `composer.lock`, `vendor/` and `public/`

Composer 2.9 or newer is recommended. Older versions lack some options, such as
updating to patch versions only (2.8), and the module says so when they are used.

Composer is used from `PATH` or the project. If there is none, the module
downloads `composer.phar` and verifies its checksum.

## Installation

```bash
composer require ochorocho/package-manager
vendor/bin/typo3 extension:setup
```

The module is found at *System > Package Manager*. Only system maintainers can
open it, and TYPO3 asks for the password again before it does.

## Settings

*System > Settings > Extension Configuration > package_manager*

| Setting             | Description                                                                 |
|---------------------|-----------------------------------------------------------------------------|
| `protectedPackages` | Comma-separated packages that can't be removed, in addition to the TYPO3 Core packages |
| `phpBinary`         | Absolute path to the PHP binary that runs Composer. Leave empty to detect it |

## Security, updates and versions

- *Installed Packages* shows known security problems and packages that are no
  longer maintained, for all packages of the project (`composer audit`).
- Update one, several or all packages. *Update all* also updates packages that
  are not TYPO3 extensions. Updates can be limited to patch versions.
- The details of a package show which packages need it (`composer why`), and can
  install another version. *Check* lists what prevents it (`composer why-not`).

## How packages are changed

1. Composer runs with `--dry-run`, and the module shows what would change.
2. After you confirm, Composer makes the changes.
3. `typo3 extension:setup` runs after an install or update.
4. All TYPO3 caches are flushed.

If `extension:setup` fails, the packages stay installed and the module shows the
output. Fix the cause and run the command again.

Only one operation runs at a time, across all users.

### Background operations

Previews and changes run in their own CLI process, so the time limits of PHP and
the web server don't stop them. You can leave or reload the module, it shows the
running operation and its result again. Each Composer command may take up to 30
minutes.

Restarting PHP-FPM or the container may stop a running operation. The module then
says so. Status and output are kept in `var/package_manager/`.

## Development

Requires [DDEV](https://ddev.com).

```bash
ddev start                        # Creates a TYPO3 instance in Build/
ddev exec composer ci:php:unit    # Unit tests
ddev exec composer ci:php:stan    # PHPStan
ddev exec composer fix:php:cs     # Code style
ddev npm ci                       # Once, for the browser tests
ddev playwright test              # Browser tests
```

Open <https://pm.ddev.site/typo3/> and log in as `admin` with `Password.1`.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).

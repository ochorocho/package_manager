# Package Manager

A TYPO3 backend module to search, install, update and remove Composer packages.
It also manages the Composer repositories of the project and their credentials.

## Requirements

- TYPO3 v14 in Composer mode. v15 is still in development, and only supported for tests
- PHP 8.2 or newer, with a PHP CLI or CGI binary of the same version as the web server's PHP
- Write access for the web server user to `composer.json`, `composer.lock`, `vendor/` and `public/`

Composer 2.9 or newer is recommended. Older versions lack some options, such as
updating to patch versions only (2.8), and the module says so when they are used.

Composer is used from `PATH` or the project. If there is none, *Composer Info*
offers to download `composer.phar` into the `bin-dir` of the project. The module
verifies its signature, and can update the file later.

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
| `allowUpgrade`      | Allows [major upgrades of TYPO3](#upgrade-to-the-next-typo3-version) outside of the Development context |

## Security, updates and versions

- *Installed Packages* shows known security problems and packages that are no
  longer maintained, for all packages of the project (`composer audit`).
- Update one, several or all packages. *Update all* also updates packages that
  are not TYPO3 extensions. Updates can be limited to patch versions.
- The details of a package show which packages need it (`composer why`), and can
  install another version. *Check* lists what prevents it (`composer why-not`).
- Packages from `require-dev` stay there when you change their version. To add a
  new one, select *Install for development only* in the search.
- If the project was installed with `--no-dev`, no operation adds the
  development packages.

## Repositories and credentials

- VCS repositories need an `https://` or SSH URL, Composer repositories an
  `https://` URL. Path and artifact repositories have to be inside the project.
  Add others to `composer.json` by hand, the module lists and removes them too.
- Credentials are written to `auth.json` of the project and never shown again.
  They are only sent to the host they are stored for, and only over HTTPS.

## Which data is sent where

| Data                                    | Receiver                                    |
|-----------------------------------------|---------------------------------------------|
| Search terms                            | packagist.org. Other repositories are searched on the server, without sending the term |
| Names of packages from packagist.org, for their versions and suggestions | packagist.org |
| Names of other packages, for their versions and suggestions | Their own repository, through Composer |
| Names of all installed packages, for security problems | packagist.org and other repositories with security data, through `composer audit` |

If the project disables Packagist (`"packagist.org": false` in `repositories`),
nothing is sent there.

## Maintenance and diagnosis

| Action                 | Where               | Command                   |
|------------------------|---------------------|---------------------------|
| Restore packages       | *Composer Info*     | `composer install`        |
| Rebuild autoloader     | *Composer Info*     | `composer dump-autoload`  |
| Clear Composer cache   | *Composer Info*     | `composer clear-cache`    |
| Raise minimum versions | *Composer Info*     | `composer bump`           |
| Run diagnosis          | *Composer Info*     | `composer diagnose`       |
| Show licenses          | *Composer Info*     | `composer licenses`, `composer fund` |
| Check readiness        | *Composer Info*     | none, compares the requirements of the installed packages with the next major version of TYPO3 |
| Update Composer        | *Composer Info* (only if the module downloaded Composer) | `composer self-update` |
| Reinstall package      | Details of a package | `composer reinstall`     |

*Composer Info* also shows whether PHP on the command line meets the requirements
of all packages (`composer check-platform-reqs`).

## Upgrade to the next TYPO3 version

*Composer Info > Check readiness* shows what prevents the next major version, the
upgrade wizards that have to run before, and the Composer commands. It changes
nothing.

In the Development context the module can also run the upgrade. Do this locally
and deploy the result, not on a production system.

1. The preview shows all changes of Composer.
2. You confirm that there is a backup of the files and the database. The dialog
   shows the commands to continue or go back. **Keep them:** if a package breaks
   the backend, the module is not available either.
3. Composer runs, then `typo3 cache:flush` and `typo3 extension:setup`, each in a
   process of its own. If Composer fails, `composer.json` and `composer.lock` are
   restored.
4. The backend is loaded again. *Composer Info* shows the upgrade wizards of the
   new version, one by one and with their questions, and what else is left to do.

Copies of `composer.json` and `composer.lock` are kept in
`var/package_manager/before-upgrade/`. They only restore the packages, the
database needs its backup.

## How packages are changed

1. Composer runs with `--dry-run`, and the module shows what would change. For
   commands without a dry run the module only asks for confirmation. The preview
   warns if files of an affected package were changed on the server
   (`composer status`), because Composer overwrites them.
2. After you confirm, Composer makes the changes.
3. `typo3 extension:setup` runs after an install, update or restore.
4. All TYPO3 caches are flushed, except after clearing the cache of Composer.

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

# Upgrades a separate TYPO3 14 to 15, with PHP 8.5
ddev exec -d /var/www/html bash Tests/Upgrade/start.sh
ddev playwright test --config=playwright.upgrade.config.ts
ddev exec -d /var/www/html bash Tests/Upgrade/unit-tests.sh
```

Open <https://pm.ddev.site/typo3/> and log in as `admin` with `Password.1`.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).

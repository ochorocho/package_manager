<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Command\RunWizardCommand;
use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\File\JsonFile;

/**
 * Composer commands that change the project
 *
 * Safety measures: always --no-interaction, dry-run by default.
 */
class ComposerService
{
    private const OPERATION_TIMEOUT = 1800; // 30 minutes
    private const SHORT_TIMEOUT = 120;

    public function __construct(
        private readonly ComposerRunner $composer,
    ) {}

    /**
     * Run TYPO3 extension:setup command after package changes
     *
     * This activates newly installed extensions and updates the database schema.
     */
    public function runExtensionSetup(): ComposerResult
    {
        return ComposerResult::fromCliResult($this->composer->runTypo3(['extension:setup', '--ansi'], self::OPERATION_TIMEOUT));
    }

    /**
     * Flush TYPO3 caches after extension changes
     */
    public function flushCache(): ComposerResult
    {
        return ComposerResult::fromCliResult($this->composer->runTypo3(['cache:flush', '--ansi'], self::SHORT_TIMEOUT));
    }

    /**
     * Require (install) one or more packages.
     *
     * @param list<string> $packages Package names, optionally with a version: "vendor/name:^1.0"
     * @param bool $dryRun When true, only simulates the operation
     */
    public function requirePackages(array $packages, bool $dryRun = true, OperationOptions $options = new OperationOptions()): ComposerResult
    {
        $arguments = ['require', ...$packages];
        // Without the option Composer moves a package from "require-dev" to "require".
        if ($options->dev || $this->areDevelopmentPackages($packages)) {
            $arguments[] = '--dev';
        }
        if (str_contains(implode(' ', $packages), ':')) {
            // Another version of an installed package mostly needs other versions of its dependencies.
            $arguments[] = '--with-all-dependencies';
        }
        return $this->executeComposerCommand($arguments, $dryRun);
    }

    /**
     * Upgrade TYPO3 and the packages that need it, see UpgradeCommand
     *
     * @param list<string> $packages Package names, optionally with a version
     */
    public function upgradePackages(array $packages, bool $dryRun = true): ComposerResult
    {
        $development = array_values(array_filter($packages, fn(string $package): bool => $this->areDevelopmentPackages([$package])));
        if ($dryRun || $development === []) {
            return $this->requirePackages($packages, $dryRun);
        }

        // One command can't change both sections of composer.json.
        $hasVersion = static fn(string $package): bool => str_contains($package, ':');
        $production = array_values(array_filter(array_diff($packages, $development), $hasVersion));
        $development = array_values(array_filter($development, $hasVersion));
        $names = array_map(static fn(string $package): string => explode(':', $package, 2)[0], $packages);
        $commands = array_filter([
            $production === [] ? null : ['require', '--no-update', ...$production],
            $development === [] ? null : ['require', '--dev', '--no-update', ...$development],
            ['update', ...$names, '--with-all-dependencies'],
        ]);

        $executed = [];
        $result = ComposerResult::failure('');
        foreach ($commands as $command) {
            $result = $this->executeComposerCommand($command, false);
            $executed[] = $result->command;
            if (!$result->success) {
                break;
            }
        }

        return new ComposerResult($result->success, $result->output, $result->errorOutput, $result->exitCode, false, implode(' && ', $executed));
    }

    public function runUpgradeWizard(string $identifier, bool $deny): ComposerResult
    {
        return $this->executeTypo3Command([RunWizardCommand::NAME, $identifier, ...($deny ? ['--deny'] : [])], 'upgrade:run ' . $identifier);
    }

    public function updateReferenceIndex(): ComposerResult
    {
        return $this->executeTypo3Command(['referenceindex:update'], 'referenceindex:update');
    }

    public function updateLanguagePacks(): ComposerResult
    {
        return $this->executeTypo3Command(['language:update'], 'language:update');
    }

    /**
     * Update the given packages, or all if there are none.
     *
     * Passes `--with-all-dependencies` so dependencies of dependencies are
     * bumped within their version constraints — matches what users expect
     * when they click "Update" on a single package.
     *
     * @param list<string> $packageNames
     */
    public function updatePackages(array $packageNames, bool $dryRun = true, OperationOptions $options = new OperationOptions()): ComposerResult
    {
        $arguments = ['update', ...$packageNames];
        if ($packageNames !== []) {
            $arguments[] = '--with-all-dependencies';
            // Without packages this option would prevent every update.
            if ($options->minimalChanges) {
                $arguments[] = '--minimal-changes';
            }
        }
        if ($options->patchOnly) {
            $arguments[] = '--patch-only';
        }
        return $this->executeComposerCommand($arguments, $dryRun);
    }

    /**
     * @param list<string> $packageNames
     */
    public function removePackages(array $packageNames, bool $dryRun = true): ComposerResult
    {
        $arguments = ['remove', ...$packageNames];
        // Without the option Composer keeps the package and still reports success.
        if ($this->areDevelopmentPackages($packageNames)) {
            $arguments[] = '--dev';
        }
        return $this->executeComposerCommand($arguments, $dryRun);
    }

    /**
     * Restore the packages in the versions of composer.lock
     */
    public function installFromLock(bool $dryRun = true): ComposerResult
    {
        return $this->executeComposerCommand(['install'], $dryRun);
    }

    /**
     * Download packages again. Composer has no dry run for it.
     *
     * @param list<string> $packageNames
     */
    public function reinstallPackages(array $packageNames): ComposerResult
    {
        return $this->executeComposerCommand(['reinstall', ...$packageNames], false);
    }

    public function dumpAutoload(): ComposerResult
    {
        return $this->executeComposerCommand(['dump-autoload'], false);
    }

    /**
     * Clear the downloads of Composer, not the cache of this module
     */
    public function clearComposerCache(): ComposerResult
    {
        return $this->executeComposerCommand(['clear-cache'], false);
    }

    /**
     * Update a composer.phar that this module downloaded. Composer verifies the signature.
     */
    public function updateComposer(): ComposerResult
    {
        return $this->executeComposerCommand(['self-update', '--2'], false);
    }

    /**
     * Raise the required versions in composer.json to the installed ones
     */
    public function bumpRequirements(bool $dryRun = true): ComposerResult
    {
        $result = $this->executeComposerCommand(['bump'], $dryRun);
        // Its dry run fails if there is something to change.
        if ($dryRun && $result->exitCode === 1 && str_contains($result->output . $result->errorOutput, 'would be updated with')) {
            return new ComposerResult(true, $result->output, $result->errorOutput, 0, true, $result->command);
        }
        return $result;
    }

    /**
     * Files that were changed in the installed packages, which an update overwrites
     *
     * @return array<string, list<string>>|null Package name => changes, null if the check failed
     */
    public function getLocalChanges(): ?array
    {
        $result = $this->composer->run(['status', '-v', '--no-interaction', '--no-ansi'], self::SHORT_TIMEOUT);
        // Bit mask: 1 = changed files, 2 = unpushed commits, 4 = other version checked out
        if ($result->exitCode < 0 || $result->exitCode > 7 || ($result->exitCode !== 0 && trim($result->output) === '')) {
            return null;
        }

        $changes = [];
        $package = null;
        foreach (explode("\n", $result->output) as $line) {
            if (preg_match('#([^/\\\\]+)[/\\\\]([^/\\\\]+):\s*$#', $line, $match) === 1 && !str_starts_with($line, ' ')) {
                // Composer only replaces the link of a local package, not its files.
                $package = is_link(rtrim($line, ": \r")) ? null : $match[1] . '/' . $match[2];
            } elseif ($package !== null && trim($line) !== '' && preg_match('/^\s+From \S+ .*to \S+/', $line) !== 1) {
                $changes[$package][] = trim($line);
            }
        }
        return $changes;
    }

    /**
     * @param list<string> $packages Package names, optionally with a version
     */
    private function areDevelopmentPackages(array $packages): bool
    {
        $development = array_map(strtolower(...), array_keys((array)(JsonFile::inProject('composer.json')->read()['require-dev'] ?? [])));
        $names = array_map(static fn(string $package): string => strtolower(explode(':', $package, 2)[0]), $packages);

        return $names !== [] && array_diff($names, $development) === [];
    }

    /**
     * Composer installs development packages by default, even if the project
     * was installed without them, as usual on production servers.
     *
     * @return list<string>
     */
    private function getNoDevOption(string $command): array
    {
        $option = match ($command) {
            'install', 'update' => '--no-dev',
            'require', 'remove' => '--update-no-dev',
            default => null,
        };
        $isInstalledWithoutDev = (JsonFile::inProject('vendor/composer/installed.json')->read()['dev'] ?? true) === false;

        return $option !== null && $isInstalledWithoutDev ? [$option] : [];
    }

    /**
     * Execute a composer command that changes something with the
     * standard non-interactive flags. Centralizes the symfony/process boilerplate
     * and the display-command formatting so the public API methods stay tiny.
     *
     * @param list<string> $args Composer subcommand + positional arguments
     */
    private function executeComposerCommand(array $args, bool $dryRun): ComposerResult
    {
        $args = [...$args, ...$this->getNoDevOption($args[0])];
        $args[] = '--no-interaction';
        if ($dryRun) {
            $args[] = '--dry-run';
        }

        return ComposerResult::fromCliResult($this->composer->run([...$args, '--ansi'], self::OPERATION_TIMEOUT), $this->buildDisplayCommand($args), $dryRun);
    }

    /**
     * @param list<string> $arguments
     * @param string $displayCommand The command an administrator would use
     */
    private function executeTypo3Command(array $arguments, string $displayCommand): ComposerResult
    {
        return ComposerResult::fromCliResult($this->composer->runTypo3([...$arguments, '--ansi'], self::OPERATION_TIMEOUT), 'typo3 ' . $displayCommand);
    }

    /**
     * Build a display-friendly command string for the UI, without "--ansi", as terminals have colors
     *
     * @param list<string> $args Composer arguments
     */
    private function buildDisplayCommand(array $args): string
    {
        return 'composer ' . implode(' ', array_map(
            fn(string $arg): string => str_contains($arg, ' ') ? '"' . $arg . '"' : $arg,
            $args
        ));
    }
}

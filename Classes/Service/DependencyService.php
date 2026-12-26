<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Cli\CliResult;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Explains why a package is installed, or why a version of it can't be
 *
 * `composer why` and `composer why-not` offer no JSON, so their table is parsed.
 *
 * @phpstan-type Dependent array{package: string, version: string, relation: string, target: string, constraint: string, isProject: bool}
 */
class DependencyService
{
    private const TIMEOUT = 120;
    // "vendor/name 1.0.0 requires (for development) other/name (^2.0)"
    private const ROW_PATTERN = '/^(\S+)\s+(\S+)\s+([a-z][a-z ()]*?)\s+(\S+)\s+\((.+)\)\s*$/m';

    public function __construct(
        private readonly ComposerService $composerService,
    ) {}

    /**
     * Packages that need the given one
     *
     * @return list<Dependent>
     * @throws ComposerCommandFailedException
     */
    public function getDependents(string $package): array
    {
        $result = $this->run(['why', '--no-interaction', '--no-ansi', '--', $package]);
        $dependents = $this->parse($result->output);

        // Exit code 1 also means that nothing needs the package.
        if ($dependents === [] && !$result->success && !str_contains($this->allOutput($result), 'There is no installed package')) {
            throw $this->failure('why', $result);
        }

        // Leaves out what the package itself replaces or provides.
        return array_values(array_filter(
            $dependents,
            static fn(array $dependent): bool => str_starts_with($dependent['relation'], 'requires')
        ));
    }

    /**
     * Packages that prevent the version
     *
     * @return array{blockers: list<Dependent>, versionFound: bool}
     * @throws ComposerCommandFailedException
     */
    public function getBlockers(string $package, string $version): array
    {
        $result = $this->run(['why-not', '--no-interaction', '--no-ansi', '--', $package, $version]);
        $blockers = $this->parse($result->output);
        $versionFound = !str_contains($this->allOutput($result), 'could not be found with constraint');

        // Exit code 1 is the normal result if there are blockers.
        if ($blockers === [] && !$result->success && $versionFound) {
            throw $this->failure('why-not', $result);
        }

        return ['blockers' => $blockers, 'versionFound' => $versionFound];
    }

    /**
     * @param list<string> $arguments
     */
    private function run(array $arguments): CliResult
    {
        return $this->composerService->runComposer($arguments, self::TIMEOUT);
    }

    /**
     * @return list<Dependent>
     */
    private function parse(string $output): array
    {
        preg_match_all(self::ROW_PATTERN, $output, $rows, PREG_SET_ORDER);
        $projectName = $this->getProjectName();

        return array_map(static fn(array $row): array => [
            'package' => $row[1],
            'version' => $row[2],
            'relation' => $row[3],
            'target' => $row[4],
            'constraint' => $row[5],
            'isProject' => $row[1] === $projectName,
        ], $rows);
    }

    /**
     * Composer uses "__root__" for a project without a name
     */
    private function getProjectName(): string
    {
        $path = Environment::getProjectPath() . '/composer.json';
        $data = is_file($path) ? json_decode((string)file_get_contents($path), true) : null;

        return is_array($data) && is_string($data['name'] ?? null) ? strtolower($data['name']) : '__root__';
    }

    private function failure(string $command, CliResult $result): ComposerCommandFailedException
    {
        // Skip "In File.php line 1:", the message follows.
        $message = trim((string)preg_replace('/^In \S+ line \d+:$/m', '', trim($result->errorOutput)));

        return new ComposerCommandFailedException(
            sprintf('"composer %s" failed: %s', $command, trim(explode("\n", $message)[0])),
            1798318007
        );
    }

    private function allOutput(CliResult $result): string
    {
        return $result->output . $result->errorOutput;
    }
}

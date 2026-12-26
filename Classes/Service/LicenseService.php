<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;

/**
 * Lists the licenses of the installed packages and how to support their authors
 */
class LicenseService
{
    private const TIMEOUT = 120;

    public function __construct(
        private readonly ComposerService $composerService,
    ) {}

    /**
     * @return array{
     *     packages: list<array{name: string, version: string, licenses: list<string>, funding: list<string>}>,
     *     hasFunding: bool
     * } hasFunding is false if the funding links could not be loaded
     * @throws ComposerCommandFailedException
     */
    public function getOverview(): array
    {
        $licenses = $this->runJson('licenses');
        if (!is_array($licenses['dependencies'] ?? null)) {
            throw new ComposerCommandFailedException('"composer licenses" returned no packages.', 1798318013);
        }
        try {
            // Needs the network, the licenses don't.
            $funding = $this->getFundingLinks();
        } catch (ComposerCommandFailedException) {
            $funding = null;
        }

        $packages = [];
        foreach ($licenses['dependencies'] as $name => $package) {
            $packages[] = [
                'name' => (string)$name,
                'version' => (string)($package['version'] ?? ''),
                'licenses' => array_values(array_map(strval(...), (array)($package['license'] ?? []))),
                'funding' => $funding[$name] ?? [],
            ];
        }

        return ['packages' => $packages, 'hasFunding' => $funding !== null];
    }

    /**
     * @return array<string, list<string>> Package name => links
     * @throws ComposerCommandFailedException
     */
    private function getFundingLinks(): array
    {
        $links = [];
        // Vendor => link => package names without the vendor
        foreach ($this->runJson('fund') as $vendor => $vendorLinks) {
            foreach ((array)$vendorLinks as $link => $names) {
                // Comes from the packages, so don't trust the scheme.
                if (preg_match('#^https?://#i', (string)$link) !== 1) {
                    continue;
                }
                foreach ((array)$names as $name) {
                    $links[$vendor . '/' . $name][] = (string)$link;
                }
            }
        }
        return $links;
    }

    /**
     * @return array<mixed>
     * @throws ComposerCommandFailedException
     */
    private function runJson(string $command): array
    {
        $result = $this->composerService->runComposer([$command, '--format=json', '--no-interaction', '--no-ansi'], self::TIMEOUT);
        $data = $result->success ? json_decode($result->output, true) : null;
        if (!is_array($data)) {
            throw new ComposerCommandFailedException(
                sprintf('"composer %s" failed: %s', $command, trim($result->errorOutput)),
                1798318014
            );
        }
        return $data;
    }
}

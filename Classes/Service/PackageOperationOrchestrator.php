<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Exception\OperationLockedException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Core\Environment;

/**
 * Coordinates the full lifecycle of a composer package mutation:
 *
 *   1. Run the composer command (require / update / remove)
 *   2. On a successful real run (not a dry run), run `typo3 extension:setup`
 *      to register new or changed extensions, then `typo3 cache:flush` to
 *      drop stale caches.
 *
 * A failing step 2 doesn't undo step 1: the packages are changed, and the
 * steps can be repeated on their own.
 */
readonly class PackageOperationOrchestrator
{
    /**
     * Removing a package only needs the cache flush
     */
    private const EXTENSION_SETUP_KINDS = ['require', 'update'];

    public function __construct(
        private ComposerService $composerService,
        private OperationLock $operationLock,
        #[Autowire(service: 'cache.package_manager')]
        private FrontendInterface $cache,
    ) {}

    /**
     * @param 'require'|'update'|'remove' $kind
     * @param list<string> $packages
     */
    public function execute(string $kind, array $packages, bool $dryRun): OperationResult
    {
        // The browser or a proxy may stop waiting, the operation must still finish
        ignore_user_abort(true);

        try {
            return $this->operationLock->run(fn(): OperationResult => $this->run($kind, $packages, $dryRun));
        } catch (OperationLockedException $e) {
            return new OperationResult($kind, $packages, ComposerResult::failure($e->getMessage(), $dryRun), null, null, '');
        }
    }

    /**
     * @param 'require'|'update'|'remove' $kind
     * @param list<string> $packages
     */
    private function run(string $kind, array $packages, bool $dryRun): OperationResult
    {
        $composerJson = $this->read('composer.json');
        $composerLock = $this->read('composer.lock');

        $composerResult = match ($kind) {
            'require' => $this->composerService->requirePackages($packages, $dryRun),
            'update' => $this->composerService->updatePackages($packages, $dryRun),
            'remove' => $this->composerService->removePackages($packages, $dryRun),
        };

        // Composer reverts composer.json itself, unless it was stopped
        if ($composerResult->timedOut && $composerJson !== null && $this->read('composer.lock') === $composerLock) {
            file_put_contents(Environment::getProjectPath() . '/composer.json', $composerJson);
        }

        $output = $composerResult->output;
        $extensionSetup = null;
        $cacheFlush = null;

        if ($composerResult->success && !$dryRun) {
            // Whatever the kind, composer.lock has likely changed and the
            // cached `composer outdated` snapshot is stale.
            $this->cache->flushByTag(PackageQueryService::CACHE_TAG_OUTDATED);

            if (in_array($kind, self::EXTENSION_SETUP_KINDS, true)) {
                $extensionSetup = $this->composerService->runExtensionSetup();
                $output .= $this->formatStep('Extension Setup', $extensionSetup);
            }

            $cacheFlush = $this->composerService->flushCache();
            $output .= $this->formatStep('Cache Flush', $cacheFlush);
        }

        return new OperationResult(
            kind: $kind,
            packages: $packages,
            composer: $composerResult,
            extensionSetup: $extensionSetup,
            cacheFlush: $cacheFlush,
            combinedOutput: $output,
        );
    }

    private function read(string $file): ?string
    {
        $path = Environment::getProjectPath() . '/' . $file;
        $content = is_file($path) ? file_get_contents($path) : false;

        return $content === false ? null : $content;
    }

    private function formatStep(string $title, ComposerResult $result): string
    {
        $heading = $result->success ? sprintf("\n\n--- %s ---\n", $title) : sprintf("\n\n--- %s (Warning) ---\n", $title);
        $body = $heading . $result->output;
        if (!$result->success && $result->errorOutput !== '') {
            $body .= "\nErrors: " . $result->errorOutput;
        }
        return $body;
    }
}

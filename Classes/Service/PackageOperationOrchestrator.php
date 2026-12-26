<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\UpdateOptions;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;

/**
 * Coordinates the full lifecycle of a composer package mutation:
 *
 *   1. Run the composer command (require / update / remove)
 *   2. On a successful real run (not a dry run), run `typo3 extension:setup`
 *      after an install or update, then `typo3 cache:flush` in any case.
 *
 * If extension:setup fails, the packages stay installed: a rollback could
 * fail as well and leave the instance in an unknown state. The result carries
 * the failure, so the user can fix the cause and run the command again.
 *
 * Each step's output is appended to a single combined output string that
 * the AJAX layer ships back to the JS client. Returns a typed result so
 * the controller can flatten it to JSON without re-implementing the
 * post-install bookkeeping per endpoint.
 */
final readonly class PackageOperationOrchestrator
{
    private const EXTENSION_SETUP_KINDS = ['require', 'update'];

    public function __construct(
        private ComposerService $composerService,
        #[Autowire(service: 'cache.package_manager')]
        private FrontendInterface $cache,
    ) {}

    /**
     * @param 'require'|'update'|'remove' $kind
     * @param list<string> $packages Empty to update all packages
     */
    public function execute(string $kind, array $packages, bool $dryRun, UpdateOptions $updateOptions = new UpdateOptions()): OperationResult
    {
        if (!$dryRun) {
            // Finish all steps, even if the browser or proxy gives up waiting.
            ignore_user_abort(true);
            set_time_limit(0);
        }

        $composerResult = match ($kind) {
            'require' => $this->composerService->requirePackages($packages, $dryRun),
            'update' => $this->composerService->updatePackages($packages, $dryRun, $updateOptions),
            'remove' => $this->composerService->removePackages($packages, $dryRun),
        };

        $output = $composerResult->output;
        $extensionSetup = null;
        $cacheFlush = null;

        if ($composerResult->success && !$dryRun) {
            // Whatever the kind, composer.lock has likely changed and the
            // cached `composer outdated` snapshot is stale.
            $this->cache->flushByTag(ComposerService::CACHE_TAG_OUTDATED);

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

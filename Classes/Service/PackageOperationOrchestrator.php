<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Ochorocho\PackageManager\Cli\AnsiText;
use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\OperationOptions;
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
    private const EXTENSION_SETUP_KINDS = ['require', 'update', 'install'];
    private const KINDS_WITHOUT_EFFECT_ON_TYPO3 = ['clear-cache', 'bump', 'self-update'];

    public function __construct(
        private ComposerService $composerService,
        #[Autowire(service: 'cache.package_manager')]
        private FrontendInterface $cache,
    ) {}

    /**
     * @param 'require'|'update'|'remove'|'install'|'reinstall'|'dump-autoload'|'clear-cache'|'bump'|'self-update' $kind
     * @param list<string> $packages Empty to update all packages
     */
    public function execute(string $kind, array $packages, bool $dryRun, OperationOptions $options = new OperationOptions()): OperationResult
    {
        // Only php-cgi has a limit here, see BackgroundOperationService.
        set_time_limit(0);

        $composerResult = match ($kind) {
            'require' => $this->composerService->requirePackages($packages, $dryRun, $options),
            'update' => $this->composerService->updatePackages($packages, $dryRun, $options),
            'remove' => $this->composerService->removePackages($packages, $dryRun),
            'install' => $this->composerService->installFromLock($dryRun),
            'reinstall' => $this->composerService->reinstallPackages($packages),
            'dump-autoload' => $this->composerService->dumpAutoload(),
            'clear-cache' => $this->composerService->clearComposerCache(),
            'bump' => $this->composerService->bumpRequirements($dryRun),
            'self-update' => $this->composerService->updateComposer(),
        };

        $output = $composerResult->output;
        $extensionSetup = null;
        $cacheFlush = null;

        if ($composerResult->success && !$dryRun && !in_array($kind, self::KINDS_WITHOUT_EFFECT_ON_TYPO3, true)) {
            // Whatever the kind, composer.lock has likely changed and the
            // cached `composer outdated` snapshot is stale.
            $this->cache->flushByTag(PackageInformationService::CACHE_TAG_OUTDATED);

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
            localChanges: $dryRun && $this->replacesFiles($composerResult) ? $this->composerService->getLocalChanges() : null,
        );
    }

    /**
     * True if installed packages are updated or removed
     */
    private function replacesFiles(ComposerResult $result): bool
    {
        return $result->success
            && preg_match('/^\s*- (?:Upgrading|Updating|Downgrading|Removing) /m', AnsiText::removeColors($result->output . "\n" . $result->errorOutput)) === 1;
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

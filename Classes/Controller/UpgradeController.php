<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Controller;

use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Ochorocho\PackageManager\Http\JsonResponder;
use Ochorocho\PackageManager\Http\OperationResponder;
use Ochorocho\PackageManager\Http\RequestInput;
use Ochorocho\PackageManager\Service\BackgroundOperationService;
use Ochorocho\PackageManager\Service\Labels;
use Ochorocho\PackageManager\Service\UpgradePermission;
use Ochorocho\PackageManager\Service\UpgradeProgress;
use Ochorocho\PackageManager\Service\UpgradeReadinessService;
use Ochorocho\PackageManager\Service\UpgradeWizardList;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Information\Typo3Version;

/**
 * AJAX endpoints to upgrade TYPO3 to the next major version
 */
#[AsController]
class UpgradeController
{
    private const STEPS = ['upgrade-continue', 'upgrade-wizard', 'reference-index', 'language-packs'];
    /**
     * Modules of the core for what has no command
     */
    private const MODULES = ['maintenance' => 'system_maintenance', 'upgrade' => 'system_upgrade'];

    public function __construct(
        private readonly OperationResponder $operations,
        private readonly BackgroundOperationService $operationService,
        private readonly UpgradeReadinessService $readinessService,
        private readonly UpgradePermission $permission,
        private readonly UpgradeProgress $progress,
        private readonly UpgradeWizardList $wizards,
        private readonly Typo3Version $typo3Version,
        private readonly UriBuilder $uriBuilder,
        private readonly JsonResponder $json,
        private readonly Labels $labels,
    ) {}

    /**
     * The packages are found out here. A request can only confirm those of its preview.
     */
    public function upgrade(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->permission->isGranted()) {
            return $this->json->error($this->labels->get('error.upgradeNotAllowed'), 403);
        }
        if ($this->isInterrupted()) {
            return $this->json->error($this->labels->get('error.upgradeInterrupted'), 409);
        }
        $input = RequestInput::fromBody($request->getParsedBody());
        if (!$input->getBool('dryRun', true)) {
            return $input->getBool('hasBackup')
                ? $this->operations->startPreviewed(
                    $input->getString('previewId'),
                    'upgrade',
                    $this->operationService->getCurrent()->packages ?? [],
                    new OperationOptions()
                )
                : $this->json->error($this->labels->get('error.backupRequired'));
        }

        try {
            $packages = $this->readinessService->check()['upgrade']['packages'];
        } catch (ComposerCommandFailedException|ComposerNotFoundException $e) {
            return $this->json->error($e->getMessage(), 500);
        }

        return $packages === []
            ? $this->json->error($this->labels->get('upgrade.none', $this->typo3Version->getMajorVersion() + 1))
            : $this->operations->start('upgrade', $packages, true, new OperationOptions());
    }

    /**
     * Upgrade wizards and other tasks before and after the upgrade
     */
    public function runStep(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::fromBody($request->getParsedBody());
        $kind = $input->getString('kind');
        if (!in_array($kind, self::STEPS, true)) {
            return $this->json->error($this->labels->get('error.unknownOperation'));
        }
        if (!$input->getBool('confirmed')) {
            return $this->json->error($this->labels->get('error.confirmationRequired'));
        }
        if ($kind === 'upgrade-continue' && in_array($this->progress->load()['step'] ?? null, [null, UpgradeProgress::STEP_COMPOSER], true)) {
            return $this->json->error($this->labels->get('error.upgradeIncomplete'), 409);
        }
        if ($kind !== 'upgrade-wizard') {
            return $this->operations->start($kind, [], false, new OperationOptions());
        }

        $identifier = $input->getStringList('packages')[0] ?? '';
        if (!$this->wizards->has($identifier)) {
            return $this->json->error($this->labels->get('error.unknownWizard', $identifier), 404);
        }

        return $this->operations->start($kind, [$identifier], false, new OperationOptions(denyWizard: $input->getBool('denyWizard')));
    }

    /**
     * The upgrade that is running or was not finished by the user yet
     */
    public function getState(ServerRequestInterface $request): ResponseInterface
    {
        $progress = $this->progress->load();
        if ($progress === null) {
            return $this->json->success(['upgrade' => null]);
        }
        $operation = $this->operationService->getCurrent();
        $isDone = $progress['step'] === UpgradeProgress::STEP_DONE;

        return $this->json->success(['upgrade' => [
            ...$progress,
            ...$this->progress->getCommands(),
            'version' => $this->typo3Version->getVersion(),
            'isInterrupted' => $this->isInterrupted(),
            'isRunning' => $operation?->kind === 'upgrade' && !$operation->dryRun && !$operation->state->isDone(),
            'wizards' => $isDone ? $this->wizards->getOpenWizards() : [],
            'modules' => $this->getModules(),
        ]]);
    }

    public function finish(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->isInterrupted()) {
            return $this->json->error($this->labels->get('error.upgradeInterrupted'), 409);
        }
        $this->progress->clear();

        return $this->json->success();
    }

    private function isInterrupted(): bool
    {
        return $this->progress->isInterrupted($this->typo3Version->getVersion());
    }

    /**
     * @return array<string, string> Name => URL, without those that are not installed
     */
    private function getModules(): array
    {
        $urls = [];
        foreach (self::MODULES as $name => $route) {
            try {
                $urls[$name] = (string)$this->uriBuilder->buildUriFromRoute($route);
            } catch (RouteNotFoundException) {
                continue;
            }
        }

        return $urls;
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Controller;

use Ochorocho\PackageManager\Dto\Operation;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Dto\OperationState;
use Ochorocho\PackageManager\Dto\PackageName;
use Ochorocho\PackageManager\Dto\VersionConstraint;
use Ochorocho\PackageManager\Http\JsonResponder;
use Ochorocho\PackageManager\Http\RequestInput;
use Ochorocho\PackageManager\Service\BackgroundOperationService;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\ComposerOutputParser;
use Ochorocho\PackageManager\Service\Labels;
use Ochorocho\PackageManager\Service\OperationResult;
use Ochorocho\PackageManager\Service\PackageInformationService;
use Ochorocho\PackageManager\Service\PackageProtectionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * Starts package operations and returns their result
 *
 * They run in the background: the response names the operation, getOperation()
 * returns its result later. There are two steps:
 * 1. A request with dryRun=true returns a preview
 * 2. A request with dryRun=false and the ID of this preview changes the project
 *
 * Composer has no dry run for some commands, they need confirmed=true instead.
 */
#[AsController]
class OperationController
{
    public function __construct(
        private readonly BackgroundOperationService $operationService,
        private readonly PackageInformationService $packageInformation,
        private readonly PackageProtectionService $protectionService,
        private readonly ComposerBinaryProvider $composerBinaryProvider,
        private readonly ComposerOutputParser $outputParser,
        private readonly Context $context,
        private readonly JsonResponder $json,
        private readonly Labels $labels,
    ) {}

    /**
     * Install (require) a package
     *
     * After successful installation, runs TYPO3 extension:setup to activate
     * the newly installed extension.
     */
    public function requirePackage(ServerRequestInterface $request): ResponseInterface
    {
        return $this->handleOperation($request, 'require');
    }

    /**
     * Update a package
     *
     * After successful update, runs TYPO3 extension:setup to apply any
     * database schema changes or other setup tasks.
     */
    public function updatePackage(ServerRequestInterface $request): ResponseInterface
    {
        return $this->handleOperation($request, 'update');
    }

    /**
     * Remove a package
     *
     * Protected packages cannot be removed.
     */
    public function removePackage(ServerRequestInterface $request): ResponseInterface
    {
        return $this->handleOperation($request, 'remove');
    }

    /**
     * @param 'require'|'update'|'remove' $kind
     */
    private function handleOperation(ServerRequestInterface $request, string $kind): ResponseInterface
    {
        $input = RequestInput::fromBody($request->getParsedBody());
        $packages = $input->getStringList('packages');
        $dryRun = $input->getBool('dryRun', true);

        // An empty list must be on purpose, as it updates everything.
        $updateAll = $kind === 'update' && $input->getBool('all');

        if ($updateAll) {
            $packages = [];
        } elseif ($packages === []) {
            return $this->json->error($this->labels->get('error.packageRequired'));
        }
        foreach ($packages as $package) {
            [$name, $constraint] = [...explode(':', $package, 2), null];
            if (!PackageName::isValid($name) || ($constraint !== null && $kind !== 'require')) {
                return $this->json->invalidPackageName();
            }
            if ($constraint !== null && !VersionConstraint::isValid($constraint)) {
                return $this->json->error($this->labels->get('error.version'));
            }
            if ($kind === 'remove' && $this->protectionService->isProtected($package)) {
                return $this->json->error($this->labels->get('error.protected', $package), 403);
            }
        }
        $options = new OperationOptions($input->getBool('patchOnly'), $input->getBool('minimalChanges'), $input->getBool('dev'));

        return $dryRun
            ? $this->startOperation($kind, $packages, true, $options)
            : $this->startPreviewedOperation($input->getString('previewId'), $kind, $packages, $options);
    }

    /**
     * Restore, repair or maintain the installation. Only "install" and "bump"
     * have a dry run, the others need the confirmation at once.
     */
    public function maintain(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::fromBody($request->getParsedBody());
        $kind = $input->getString('kind');
        if (!in_array($kind, ['install', 'reinstall', 'dump-autoload', 'clear-cache', 'bump', 'self-update'], true)) {
            return $this->json->error($this->labels->get('error.unknownOperation'));
        }

        if ($kind === 'self-update' && !$this->composerBinaryProvider->isDownloaded()) {
            return $this->json->error($this->labels->get('error.composerNotDownloaded'));
        }

        $packages = $kind === 'reinstall' ? $input->getStringList('packages') : [];
        if ($kind === 'reinstall' && $packages === []) {
            return $this->json->error($this->labels->get('error.packageRequired'));
        }
        foreach ($packages as $package) {
            if (!PackageName::isValid($package)) {
                return $this->json->invalidPackageName();
            }
            if (!isset($this->packageInformation->getInstalledPackages()[$package])) {
                return $this->json->error($this->labels->get('error.notInstalled', $package), 404);
            }
        }

        if (in_array($kind, ['install', 'bump'], true)) {
            return $input->getBool('dryRun', true)
                ? $this->startOperation($kind, [], true, new OperationOptions())
                : $this->startPreviewedOperation($input->getString('previewId'), $kind, [], new OperationOptions());
        }
        if (!$input->getBool('confirmed')) {
            return $this->json->error($this->labels->get('error.confirmationRequired'));
        }

        return $this->startOperation($kind, $packages, false, new OperationOptions());
    }

    /**
     * Return the running or last operation, including its result when it is done
     */
    public function getOperation(ServerRequestInterface $request): ResponseInterface
    {
        $operation = $this->operationService->getCurrent();

        return $this->json->success([
            'operation' => $operation === null ? null : $this->describeOperation($operation),
        ]);
    }

    /**
     * Only what the user saw in the preview is executed
     *
     * @param 'require'|'update'|'remove'|'install'|'bump' $kind
     * @param list<string> $packages
     */
    private function startPreviewedOperation(string $previewId, string $kind, array $packages, OperationOptions $options): JsonResponse
    {
        if ($previewId === '') {
            return $this->json->error($this->labels->get('error.confirmationRequired'));
        }
        if (!$this->operationService->isPreviewed($previewId, $kind, $packages, $options, $this->getUserId())) {
            return $this->json->error($this->labels->get('error.previewOutdated'), 409);
        }

        return $this->startOperation($kind, $packages, false, $options);
    }

    /**
     * @param 'require'|'update'|'remove'|'install'|'reinstall'|'dump-autoload'|'clear-cache'|'bump'|'self-update' $kind
     * @param list<string> $packages
     */
    private function startOperation(string $kind, array $packages, bool $dryRun, OperationOptions $options): JsonResponse
    {
        return $this->json->run(fn(): array => [
            'operation' => $this->describeOperation(
                $this->operationService->start($kind, $packages, $dryRun, $options, $this->getUserId())
            ),
        ], 202);
    }

    /**
     * @return array<string, mixed>
     */
    private function describeOperation(Operation $operation): array
    {
        $result = $operation->result === null ? null : $this->describeResult($operation->result);
        if ($result !== null && $operation->state === OperationState::Aborted) {
            // The first line is the reason, output of the process may follow.
            $result['parsed']['errors'] = [explode("\n", $result['errorOutput'])[0]];
        }

        return [
            'id' => $operation->id,
            'kind' => $operation->kind,
            'packages' => $operation->packages,
            'dryRun' => $operation->dryRun,
            'isDone' => $operation->state->isDone(),
            'isOwn' => $operation->userId === $this->getUserId(),
            'result' => $result,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function describeResult(OperationResult $result): array
    {
        $composer = $result->composer;
        $parsed = $this->outputParser->parse($composer->output, $composer->errorOutput, $composer->success);

        return [
            'status' => $composer->success ? 'ok' : 'error',
            'success' => $composer->success,
            'operation' => $result->kind,
            'packages' => $result->packages,
            'dryRun' => $composer->isDryRun,
            'command' => $composer->command,
            'output' => $result->combinedOutput,
            'errorOutput' => $composer->errorOutput,
            'exitCode' => $composer->exitCode,
            'parsed' => $parsed,
            // Only the packages whose files are replaced
            'localChanges' => array_intersect_key($result->localChanges ?? [], array_column($parsed['operations'], 'action', 'package')),
            'extensionSetupRan' => $result->ranExtensionSetup(),
            'extensionSetupSuccess' => $result->extensionSetupSucceeded(),
            'extensionSetupOutput' => trim(($result->extensionSetup->output ?? '') . "\n" . ($result->extensionSetup->errorOutput ?? '')),
            'cacheFlushRan' => $result->ranCacheFlush(),
            'cacheFlushSuccess' => $result->cacheFlushSucceeded(),
        ];
    }

    private function getUserId(): int
    {
        return (int)$this->context->getPropertyFromAspect('backend.user', 'id', 0);
    }
}

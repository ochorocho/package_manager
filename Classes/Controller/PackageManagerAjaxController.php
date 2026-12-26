<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Controller;

use Ochorocho\PackageManager\Cli\PhpBinaryProvider;
use Ochorocho\PackageManager\Dto\AuthType;
use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\Operation;
use Ochorocho\PackageManager\Dto\OperationOptions;
use Ochorocho\PackageManager\Dto\OperationState;
use Ochorocho\PackageManager\Dto\PackageInfo;
use Ochorocho\PackageManager\Dto\PackageName;
use Ochorocho\PackageManager\Dto\RepositoryRules;
use Ochorocho\PackageManager\Dto\VersionConstraint;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Ochorocho\PackageManager\Exception\OperationInProgressException;
use Ochorocho\PackageManager\Http\RequestInput;
use Ochorocho\PackageManager\Search\PackageSearchService;
use Ochorocho\PackageManager\Service\BackgroundOperationService;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\ComposerDownloader;
use Ochorocho\PackageManager\Service\ComposerOutputParser;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\DependencyService;
use Ochorocho\PackageManager\Service\DiagnosisService;
use Ochorocho\PackageManager\Service\Labels;
use Ochorocho\PackageManager\Service\LicenseService;
use Ochorocho\PackageManager\Service\OperationLock;
use Ochorocho\PackageManager\Service\OperationResult;
use Ochorocho\PackageManager\Service\PackageDetailsService;
use Ochorocho\PackageManager\Service\PackageProtectionService;
use Ochorocho\PackageManager\Service\RepositoryService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * AJAX controller for Package Manager operations
 *
 * All endpoints return JSON responses. Mutation operations (require, update, remove)
 * run in the background: the response names the operation, and getOperation()
 * returns its result later. They follow a two-step workflow:
 * 1. First call with dryRun=true returns a preview of what would happen
 * 2. Second call with dryRun=false and confirmed=true executes the operation
 */
#[AsController]
class PackageManagerAjaxController
{
    public function __construct(
        private readonly ComposerService $composerService,
        private readonly PackageDetailsService $packageDetailsService,
        private readonly PackageProtectionService $protectionService,
        private readonly RepositoryService $repositoryService,
        private readonly PackageSearchService $packageSearchService,
        private readonly BackgroundOperationService $operationService,
        private readonly PhpBinaryProvider $phpBinaryProvider,
        private readonly ComposerBinaryProvider $composerBinaryProvider,
        private readonly ComposerDownloader $composerDownloader,
        private readonly ComposerOutputParser $outputParser,
        private readonly OperationLock $operationLock,
        private readonly Labels $labels,
        private readonly DependencyService $dependencyService,
        private readonly DiagnosisService $diagnosisService,
        private readonly LicenseService $licenseService,
        private readonly Context $context,
    ) {}

    /**
     * Return the list of installed TYPO3 extension packages.
     *
     * Fast by design — reads `vendor/composer/installed.json` only, no
     * network. "Update available" information comes from a separate
     * `/package-manager/outdated` request so the tab can paint
     * immediately.
     */
    public function getInstalledPackages(ServerRequestInterface $request): ResponseInterface
    {
        $packages = $this->composerService->getInstalledTypo3Packages();

        $result = [];
        foreach ($packages as $name => $package) {
            $result[] = [
                'name' => $package['name'],
                'version' => $package['version'],
                'description' => $package['description'],
                'type' => $package['type'],
                'isProtected' => $this->protectionService->isProtected($name),
            ];
        }
        usort($result, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return new JsonResponse([
            'status' => 'ok',
            'packages' => $result,
        ]);
    }

    /**
     * Return the `composer outdated` map for all installed packages.
     *
     * Served from the `cache.package_manager` frontend with a 15-minute
     * TTL; invalidated on any successful require/update/remove via the
     * `composer_outdated` tag. Pass `?force=1` to bypass the cache.
     */
    public function getOutdatedPackages(ServerRequestInterface $request): ResponseInterface
    {
        $force = RequestInput::fromQuery($request)->getBool('force');

        return $this->respond(fn(): JsonResponse => new JsonResponse([
            'status' => 'ok',
            'outdated' => $this->composerService->getOutdatedPackagesCached($force),
        ]));
    }

    /**
     * Return known security problems and abandoned packages. Pass `?force=1` to bypass the cache.
     */
    public function getAudit(ServerRequestInterface $request): ResponseInterface
    {
        $force = RequestInput::fromQuery($request)->getBool('force');

        return $this->respond(fn(): JsonResponse => new JsonResponse([
            'status' => 'ok',
            ...$this->composerService->getAuditCached($force),
        ]));
    }

    /**
     * Return the packages that need the given one
     */
    public function getDependents(ServerRequestInterface $request): ResponseInterface
    {
        $package = RequestInput::fromQuery($request)->getString('package');
        if (!PackageName::isValid($package)) {
            return $this->invalidPackageNameResponse();
        }

        return $this->respond(fn(): JsonResponse => new JsonResponse([
            'status' => 'ok',
            'dependents' => $this->dependencyService->getDependents($package),
        ]));
    }

    /**
     * Return the packages that prevent a version of the given one
     */
    public function getBlockers(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::fromQuery($request);
        $package = $input->getString('package');
        $version = $input->getString('version');
        if (!PackageName::isValid($package)) {
            return $this->invalidPackageNameResponse();
        }
        if (!VersionConstraint::isValid($version)) {
            return $this->errorResponse($this->labels->get('error.version'), 400);
        }

        return $this->respond(fn(): JsonResponse => new JsonResponse([
            'status' => 'ok',
            ...$this->dependencyService->getBlockers($package, $version),
        ]));
    }

    /**
     * Get detailed information about a specific package
     *
     * Combines local composer info with Packagist version data for a complete view.
     */
    public function getPackageInfo(ServerRequestInterface $request): ResponseInterface
    {
        $packageName = RequestInput::fromQuery($request)->getString('package');
        if (!PackageName::isValid($packageName)) {
            return $this->invalidPackageNameResponse();
        }
        if (!isset($this->composerService->getInstalledPackages()[$packageName])) {
            return $this->errorResponse($this->labels->get('error.notInstalled', $packageName), 404);
        }

        return $this->respond(function () use ($packageName): JsonResponse {
            $info = $this->composerService->getPackageInfo($packageName);
            $info['availableVersions'] = $this->packageDetailsService->getVersions($packageName);

            return new JsonResponse([
                'status' => 'ok',
                'info' => $info,
            ]);
        });
    }

    /**
     * Search for packages across all configured repositories and Packagist
     */
    public function searchPackages(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::fromQuery($request);
        $query = $input->getString('q');
        $page = max(1, (int)$input->getString('page', '1'));

        if ($query === '') {
            return new JsonResponse([
                'status' => 'ok',
                'packages' => [],
                'localResults' => [],
                'sources' => [],
                'total' => 0,
                'page' => $page,
                'perPage' => 15,
                'totalPages' => 0,
            ]);
        }

        $searchResult = $this->packageSearchService->search($query, $page, $input->getBool('extensionsOnly'));
        $installed = $this->composerService->getInstalledPackages();
        $packagist = $searchResult['packagistResults'];

        return new JsonResponse([
            'status' => 'ok',
            'packages' => $this->addInstallationStatus($packagist['packages'], $installed),
            'localResults' => $this->addInstallationStatus($searchResult['localResults'], $installed),
            'sources' => $searchResult['sources'],
            'total' => $packagist['total'],
            'page' => $packagist['page'],
            'perPage' => $packagist['perPage'],
            'totalPages' => $packagist['totalPages'],
        ]);
    }

    /**
     * Install (require) a package
     *
     * Two-step workflow:
     * - POST with dryRun=true (default) returns preview
     * - POST with dryRun=false and confirmed=true executes installation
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
     * Two-step workflow:
     * - POST with dryRun=true (default) returns preview
     * - POST with dryRun=false and confirmed=true executes update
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
     * Two-step workflow:
     * - POST with dryRun=true (default) returns preview
     * - POST with dryRun=false and confirmed=true executes removal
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
            return $this->errorResponse($this->labels->get('error.packageRequired'), 400);
        }
        foreach ($packages as $package) {
            [$name, $constraint] = [...explode(':', $package, 2), null];
            if (!PackageName::isValid($name) || ($constraint !== null && $kind !== 'require')) {
                return $this->invalidPackageNameResponse();
            }
            if ($constraint !== null && !VersionConstraint::isValid($constraint)) {
                return $this->errorResponse($this->labels->get('error.version'), 400);
            }
            if ($kind === 'remove' && $this->protectionService->isProtected($package)) {
                return $this->errorResponse($this->labels->get('error.protected', $package), 403);
            }
        }
        if (!$dryRun && !$input->getBool('confirmed')) {
            return $this->errorResponse($this->labels->get('error.confirmationRequired'), 400);
        }

        $options = new OperationOptions($input->getBool('patchOnly'), $input->getBool('minimalChanges'), $input->getBool('dev'));

        return $this->startOperation($kind, $packages, $dryRun, $options);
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
            return $this->errorResponse($this->labels->get('error.unknownOperation'), 400);
        }

        if ($kind === 'self-update' && !$this->composerBinaryProvider->isDownloaded()) {
            return $this->errorResponse($this->labels->get('error.composerNotDownloaded'), 400);
        }

        $packages = $kind === 'reinstall' ? $input->getStringList('packages') : [];
        if ($kind === 'reinstall' && $packages === []) {
            return $this->errorResponse($this->labels->get('error.packageRequired'), 400);
        }
        foreach ($packages as $package) {
            if (!PackageName::isValid($package)) {
                return $this->invalidPackageNameResponse();
            }
            if (!isset($this->composerService->getInstalledPackages()[$package])) {
                return $this->errorResponse($this->labels->get('error.notInstalled', $package), 404);
            }
        }

        $dryRun = in_array($kind, ['install', 'bump'], true) && $input->getBool('dryRun', true);
        if (!$dryRun && !$input->getBool('confirmed')) {
            return $this->errorResponse($this->labels->get('error.confirmationRequired'), 400);
        }

        return $this->startOperation($kind, $packages, $dryRun, new OperationOptions());
    }

    /**
     * Run "composer diagnose"
     */
    public function diagnose(ServerRequestInterface $request): ResponseInterface
    {
        return $this->respond(fn(): JsonResponse => new JsonResponse([
            'status' => 'ok',
            ...$this->diagnosisService->diagnose(),
        ]));
    }

    /**
     * Return licenses and funding links of all packages
     */
    public function getLicenses(ServerRequestInterface $request): ResponseInterface
    {
        return $this->respond(fn(): JsonResponse => new JsonResponse([
            'status' => 'ok',
            ...$this->licenseService->getOverview(),
        ]));
    }

    /**
     * @param 'require'|'update'|'remove'|'install'|'reinstall'|'dump-autoload'|'clear-cache'|'bump'|'self-update' $kind
     * @param list<string> $packages
     */
    private function startOperation(string $kind, array $packages, bool $dryRun, OperationOptions $options): JsonResponse
    {
        return $this->respond(fn(): JsonResponse => new JsonResponse([
            'status' => 'ok',
            'operation' => $this->describeOperation(
                $this->operationService->start($kind, $packages, $dryRun, $options, $this->getUserId())
            ),
        ], 202));
    }

    /**
     * Return the running or last operation, including its result when it is done
     */
    public function getOperation(ServerRequestInterface $request): ResponseInterface
    {
        $operation = $this->operationService->getCurrent();

        return new JsonResponse([
            'status' => 'ok',
            'operation' => $operation === null ? null : $this->describeOperation($operation),
        ]);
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

    private function getUserId(): int
    {
        return (int)$this->context->getPropertyFromAspect('backend.user', 'id', 0);
    }

    /**
     * Turns the expected failures into a JSON error the frontend can show
     *
     * @param callable(): JsonResponse $action
     */
    private function respond(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (OperationInProgressException) {
            return $this->errorResponse($this->labels->get('error.operationInProgress'), 409);
        } catch (ComposerCommandFailedException|ComposerNotFoundException $e) {
            return $this->errorResponse($e->getMessage(), 500);
        }
    }

    /**
     * @param array<PackageInfo> $packages
     * @param array<string, array<string, mixed>> $installed
     * @return list<array<string, mixed>>
     */
    private function addInstallationStatus(array $packages, array $installed): array
    {
        return array_values(array_map(
            fn(PackageInfo $package): array => $package->withInstallationStatus(
                isset($installed[$package->name]),
                $installed[$package->name]['version'] ?? '',
                false,
                $this->protectionService->isProtected($package->name)
            )->toArray(),
            $packages
        ));
    }

    private function invalidPackageNameResponse(): JsonResponse
    {
        return $this->errorResponse($this->labels->get('error.packageName'), 400);
    }

    private function errorResponse(string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'status' => 'error',
            'message' => $message,
        ], $status);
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

    /**
     * Get composer and system information
     */
    public function getComposerInfo(ServerRequestInterface $request): ResponseInterface
    {
        $composerAvailable = $this->composerBinaryProvider->isAvailable();
        $phpBinary = $this->phpBinaryProvider->get();

        $info = [
            'composerAvailable' => $composerAvailable,
            'downloadPath' => $composerAvailable ? '' : $this->composerBinaryProvider->getDownloadPath(),
            'phpVersion' => PHP_VERSION,
            'phpBinary' => $phpBinary->toArray(),
            'protectedPackages' => $this->protectionService->getProtectedPackages(),
        ];

        if ($composerAvailable && $phpBinary->isUsable()) {
            $info['binaryInfo'] = $this->composerService->getComposerBinaryInfo();
            $info['diagnostics'] = [
                ...$this->composerService->getComposerDiagnostics(),
                'unmetRequirements' => $this->diagnosisService->getUnmetPlatformRequirements(),
            ];
        }

        return new JsonResponse([
            'status' => 'ok',
            'info' => $info,
        ]);
    }

    /**
     * Download composer.phar if there is no Composer
     */
    public function downloadComposer(ServerRequestInterface $request): ResponseInterface
    {
        if (!RequestInput::fromBody($request->getParsedBody())->getBool('confirmed')) {
            return $this->errorResponse($this->labels->get('error.confirmationRequired'), 400);
        }
        if ($this->composerBinaryProvider->isAvailable()) {
            return $this->errorResponse($this->labels->get('error.composerAvailable'), 409);
        }

        return $this->respond(fn(): JsonResponse => new JsonResponse([
            'status' => 'ok',
            'path' => $this->operationLock->run($this->composerDownloader->download(...)),
        ]));
    }

    /**
     * Clear all search caches (Packagist + local repositories) and the detected PHP binary
     */
    public function clearCache(ServerRequestInterface $request): ResponseInterface
    {
        $this->packageSearchService->clearCache();
        $this->phpBinaryProvider->clearCache();

        return new JsonResponse([
            'status' => 'ok',
        ]);
    }

    /**
     * Get dependency tree for all installed packages
     */
    public function getDependencyTree(ServerRequestInterface $request): ResponseInterface
    {
        $directOnly = RequestInput::fromQuery($request)->getBool('directOnly');

        return $this->respond(fn(): JsonResponse => new JsonResponse([
            'status' => 'ok',
            'tree' => $this->composerService->getDependencyTree($directOnly),
        ]));
    }

    /**
     * Get suggested packages for a specific package
     */
    public function getPackageSuggestions(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::fromQuery($request);
        $packageName = $input->getString('package');
        if (!PackageName::isValid($packageName)) {
            return $this->invalidPackageNameResponse();
        }

        // Leaves out suggested PHP extensions ("ext-gd"), Composer can't install them.
        $suggestions = array_filter(
            $this->packageDetailsService->getSuggestions($packageName, $input->getBool('isPublic')),
            static fn(string $name): bool => PackageName::isValid($name),
            ARRAY_FILTER_USE_KEY
        );

        return new JsonResponse([
            'status' => 'ok',
            'suggestions' => $suggestions,
        ]);
    }

    /**
     * Get configured repositories and authentication entries
     */
    public function getRepositories(ServerRequestInterface $request): ResponseInterface
    {
        return new JsonResponse([
            'status' => 'ok',
            'repositories' => $this->repositoryService->listRepositories(),
            'auth' => $this->repositoryService->listAuth(),
            'authTypes' => array_map(static fn(AuthType $type): array => $type->toArray(), AuthType::cases()),
        ]);
    }

    /**
     * Add a repository to composer.json
     */
    public function addRepository(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::fromBody($request->getParsedBody());
        $name = $input->getString('name');
        $type = $input->getString('type');
        $url = $input->getString('url');

        if ($name === '' || $type === '' || $url === '') {
            return $this->errorResponse($this->labels->get('error.repositoryIncomplete'), 400);
        }
        if (!RepositoryRules::isValidName($name)) {
            return $this->errorResponse($this->labels->get('modal.addRepo.validation.namePattern'), 400);
        }
        if (!in_array($type, RepositoryRules::TYPES, true)) {
            return $this->errorResponse($this->labels->get('error.repositoryType', implode(', ', RepositoryRules::TYPES)), 400);
        }
        if (!RepositoryRules::isValidUrl($type, $url)) {
            return $this->errorResponse($this->labels->get('error.repositoryUrl.' . $type), 400);
        }

        return $this->changeConfiguration(fn(): ComposerResult => $this->repositoryService->addRepository($name, $type, $url));
    }

    /**
     * Remove a repository from composer.json
     */
    public function removeRepository(ServerRequestInterface $request): ResponseInterface
    {
        $name = RequestInput::fromBody($request->getParsedBody())->getString('name');
        if ($name === '') {
            return $this->errorResponse($this->labels->get('modal.addRepo.validation.nameRequired'), 400);
        }

        return $this->changeConfiguration(fn(): ComposerResult => $this->repositoryService->removeRepository($name));
    }

    /**
     * Get configured authentication entries (host + type only, never credentials)
     */
    public function getAuth(ServerRequestInterface $request): ResponseInterface
    {
        return new JsonResponse([
            'status' => 'ok',
            'auth' => $this->repositoryService->listAuth(),
        ]);
    }

    /**
     * Set authentication for a host
     */
    public function setAuth(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::fromBody($request->getParsedBody());
        $type = $input->getString('type');
        $host = $input->getString('host');
        $credentials = $input->getArray('credentials');

        if ($type === '' || $host === '') {
            return $this->errorResponse($this->labels->get('error.authIncomplete'), 400);
        }

        if (!RepositoryRules::isValidHost($host)) {
            return $this->errorResponse($this->labels->get('error.authHost'), 400);
        }

        return $this->changeConfiguration(fn(): ComposerResult => $this->repositoryService->setAuth($type, $host, $credentials));
    }

    /**
     * Remove authentication for a host
     */
    public function removeAuth(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::fromBody($request->getParsedBody());
        $type = $input->getString('type');
        $host = $input->getString('host');

        if ($type === '' || $host === '') {
            return $this->errorResponse($this->labels->get('error.authIncomplete'), 400);
        }

        return $this->changeConfiguration(fn(): ComposerResult => $this->repositoryService->removeAuth($type, $host));
    }

    /**
     * @param callable(): ComposerResult $change
     */
    private function changeConfiguration(callable $change): JsonResponse
    {
        return $this->respond(function () use ($change): JsonResponse {
            $result = $this->operationLock->run($change);

            return new JsonResponse([
                'status' => $result->success ? 'ok' : 'error',
                'success' => $result->success,
                'command' => $result->command,
                'output' => $result->output,
                'errorOutput' => $result->errorOutput,
            ]);
        });
    }
}

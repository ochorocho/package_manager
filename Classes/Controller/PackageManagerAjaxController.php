<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Controller;

use Ochorocho\PackageManager\Cli\PhpBinaryProvider;
use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\PackageInfo;
use Ochorocho\PackageManager\Dto\PackageName;
use Ochorocho\PackageManager\Exception\ComposerCommandFailedException;
use Ochorocho\PackageManager\Exception\ComposerNotFoundException;
use Ochorocho\PackageManager\Exception\OperationInProgressException;
use Ochorocho\PackageManager\Http\RequestInput;
use Ochorocho\PackageManager\Search\PackageSearchService;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\ComposerOutputParser;
use Ochorocho\PackageManager\Service\ComposerService;
use Ochorocho\PackageManager\Service\OperationLock;
use Ochorocho\PackageManager\Service\OperationResult;
use Ochorocho\PackageManager\Service\PackageOperationOrchestrator;
use Ochorocho\PackageManager\Service\PackageProtectionService;
use Ochorocho\PackageManager\Service\PackagistService;
use Ochorocho\PackageManager\Service\RepositoryService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * AJAX controller for Package Manager operations
 *
 * All endpoints return JSON responses. Mutation operations (require, update, remove)
 * follow a two-step workflow:
 * 1. First call with dryRun=true returns a preview of what would happen
 * 2. Second call with dryRun=false and confirmed=true executes the operation
 */
#[AsController]
class PackageManagerAjaxController
{
    private const REPOSITORY_TYPES = ['vcs', 'composer', 'path', 'artifact'];

    public function __construct(
        private readonly ComposerService $composerService,
        private readonly PackagistService $packagistService,
        private readonly PackageProtectionService $protectionService,
        private readonly RepositoryService $repositoryService,
        private readonly PackageSearchService $packageSearchService,
        private readonly PackageOperationOrchestrator $operationOrchestrator,
        private readonly PhpBinaryProvider $phpBinaryProvider,
        private readonly ComposerBinaryProvider $composerBinaryProvider,
        private readonly ComposerOutputParser $outputParser,
        private readonly OperationLock $operationLock,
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
            return $this->errorResponse(sprintf('Package "%s" is not installed', $packageName), 404);
        }

        return $this->respond(function () use ($packageName): JsonResponse {
            $info = $this->composerService->getPackageInfo($packageName);
            $info['availableVersions'] = $this->packagistService->getPackageVersions($packageName);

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

        $searchResult = $this->packageSearchService->search($query, $page);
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
        return $this->handleOperation($request, 'require', 'installation');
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
        return $this->handleOperation($request, 'update', 'update');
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
        return $this->handleOperation($request, 'remove', 'removal. Please review the dry-run output first');
    }

    /**
     * @param 'require'|'update'|'remove' $kind
     */
    private function handleOperation(ServerRequestInterface $request, string $kind, string $action): ResponseInterface
    {
        $input = RequestInput::fromBody($request->getParsedBody());
        $packages = $input->getStringList('packages');
        $dryRun = $input->getBool('dryRun', true);

        if ($packages === []) {
            return $this->errorResponse('At least one package name is required', 400);
        }
        foreach ($packages as $package) {
            if (!PackageName::isValid($package)) {
                return $this->invalidPackageNameResponse();
            }
            if ($kind === 'remove' && $this->protectionService->isProtected($package)) {
                return $this->errorResponse(sprintf(
                    'Package "%s" is protected and cannot be removed. Protected packages are critical for system stability.',
                    $package
                ), 403);
            }
        }
        if (!$dryRun && !$input->getBool('confirmed')) {
            return $this->errorResponse(sprintf('Confirmation required for actual %s', $action), 400);
        }

        return $this->respond(fn(): JsonResponse => $this->operationResponse(
            $this->operationLock->run(fn(): OperationResult => $this->operationOrchestrator->execute($kind, $packages, $dryRun))
        ));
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
        } catch (OperationInProgressException $e) {
            return $this->errorResponse($e->getMessage(), 409);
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
        return $this->errorResponse('Invalid package name format. Expected format: vendor/package-name', 400);
    }

    private function errorResponse(string $message, int $status): JsonResponse
    {
        return new JsonResponse([
            'status' => 'error',
            'message' => $message,
        ], $status);
    }

    private function operationResponse(OperationResult $result): JsonResponse
    {
        $composer = $result->composer;
        $parsed = $this->outputParser->parse($composer->output, $composer->errorOutput, $composer->success);

        return new JsonResponse([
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
            'extensionSetupRan' => $result->ranExtensionSetup(),
            'extensionSetupSuccess' => $result->extensionSetupSucceeded(),
            'extensionSetupOutput' => trim(($result->extensionSetup->output ?? '') . "\n" . ($result->extensionSetup->errorOutput ?? '')),
            'cacheFlushRan' => $result->ranCacheFlush(),
            'cacheFlushSuccess' => $result->cacheFlushSucceeded(),
        ]);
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
            'phpVersion' => PHP_VERSION,
            'phpBinary' => $phpBinary->toArray(),
            'protectedPackages' => $this->protectionService->getProtectedPackages(),
        ];

        if ($composerAvailable && $phpBinary->isUsable()) {
            $info['binaryInfo'] = $this->composerService->getComposerBinaryInfo();
            $info['diagnostics'] = $this->composerService->getComposerDiagnostics();
        }

        return new JsonResponse([
            'status' => 'ok',
            'info' => $info,
        ]);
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
            'message' => 'Cache cleared successfully',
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
        $packageName = RequestInput::fromQuery($request)->getString('package');
        if (!PackageName::isValid($packageName)) {
            return $this->invalidPackageNameResponse();
        }

        // Leaves out suggested PHP extensions ("ext-gd"), Composer can't install them.
        $suggestions = array_filter(
            $this->packagistService->getPackageSuggestions($packageName),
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
            return $this->errorResponse('Name, type, and URL are required', 400);
        }
        if (preg_match('/^[a-zA-Z0-9_-]+$/D', $name) !== 1) {
            return $this->errorResponse('Repository name must contain only letters, numbers, hyphens, and underscores', 400);
        }
        if (!in_array($type, self::REPOSITORY_TYPES, true)) {
            return $this->errorResponse('Invalid repository type. Allowed: ' . implode(', ', self::REPOSITORY_TYPES), 400);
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
            return $this->errorResponse('Repository name is required', 400);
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
            return $this->errorResponse('Auth type and host are required', 400);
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
            return $this->errorResponse('Auth type and host are required', 400);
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

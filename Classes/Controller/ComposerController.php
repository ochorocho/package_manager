<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Controller;

use Ochorocho\PackageManager\Cli\PhpBinaryProvider;
use Ochorocho\PackageManager\Http\JsonResponder;
use Ochorocho\PackageManager\Http\RequestInput;
use Ochorocho\PackageManager\Search\PackageSearchService;
use Ochorocho\PackageManager\Service\ComposerBinaryProvider;
use Ochorocho\PackageManager\Service\ComposerDownloader;
use Ochorocho\PackageManager\Service\DiagnosisService;
use Ochorocho\PackageManager\Service\Labels;
use Ochorocho\PackageManager\Service\OperationLock;
use Ochorocho\PackageManager\Service\PackageProtectionService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;

/**
 * Composer and PHP of the server
 */
#[AsController]
class ComposerController
{
    public function __construct(
        private readonly ComposerBinaryProvider $composerBinaryProvider,
        private readonly PhpBinaryProvider $phpBinaryProvider,
        private readonly ComposerDownloader $composerDownloader,
        private readonly DiagnosisService $diagnosisService,
        private readonly PackageProtectionService $protectionService,
        private readonly PackageSearchService $packageSearchService,
        private readonly OperationLock $operationLock,
        private readonly JsonResponder $json,
        private readonly Labels $labels,
    ) {}

    /**
     * What is known about Composer and PHP without running Composer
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
            $info['binaryInfo'] = $this->diagnosisService->getComposerBinaryInfo();
        }

        return $this->json->success([
            'info' => $info,
        ]);
    }

    /**
     * The slow part of the information, which needs Composer
     */
    public function getComposerChecks(ServerRequestInterface $request): ResponseInterface
    {
        return $this->json->run(fn(): array => ['checks' => $this->diagnosisService->getComposerChecks()]);
    }

    /**
     * Run "composer diagnose"
     */
    public function diagnose(ServerRequestInterface $request): ResponseInterface
    {
        return $this->json->run(fn(): array => $this->diagnosisService->diagnose());
    }

    /**
     * Download composer.phar if there is no Composer
     */
    public function downloadComposer(ServerRequestInterface $request): ResponseInterface
    {
        if (!RequestInput::fromBody($request->getParsedBody())->getBool('confirmed')) {
            return $this->json->error($this->labels->get('error.confirmationRequired'));
        }
        if ($this->composerBinaryProvider->isAvailable()) {
            return $this->json->error($this->labels->get('error.composerAvailable'), 409);
        }

        return $this->json->run(fn(): array => [
            'path' => $this->operationLock->run($this->composerDownloader->download(...)),
        ]);
    }

    /**
     * Clear all search caches (Packagist + local repositories), the detected PHP binary and the checks
     */
    public function clearCache(ServerRequestInterface $request): ResponseInterface
    {
        switch (RequestInput::fromBody($request->getParsedBody())->getString('page')) {
            case 'search':
                $this->packageSearchService->clearCache();
                break;
            case 'composer':
                $this->phpBinaryProvider->clearCache();
                $this->diagnosisService->clearCache();
                break;
            default:
                return $this->json->error($this->labels->get('error.cachePage'));
        }

        return $this->json->success();
    }
}

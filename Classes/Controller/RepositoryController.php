<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Controller;

use Ochorocho\PackageManager\Dto\AuthType;
use Ochorocho\PackageManager\Dto\ComposerResult;
use Ochorocho\PackageManager\Dto\RepositoryRules;
use Ochorocho\PackageManager\Http\JsonResponder;
use Ochorocho\PackageManager\Http\RequestInput;
use Ochorocho\PackageManager\Service\CredentialCheck;
use Ochorocho\PackageManager\Service\Labels;
use Ochorocho\PackageManager\Service\OperationLock;
use Ochorocho\PackageManager\Service\RemoteRepositoryCheck;
use Ochorocho\PackageManager\Service\RepositoryDirectoryCheck;
use Ochorocho\PackageManager\Service\RepositoryService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Core\Http\JsonResponse;

/**
 * Repositories in composer.json and credentials in auth.json
 */
#[AsController]
class RepositoryController
{
    public function __construct(
        private readonly RepositoryService $repositoryService,
        private readonly RepositoryDirectoryCheck $directoryCheck,
        private readonly RemoteRepositoryCheck $remoteCheck,
        private readonly CredentialCheck $credentialCheck,
        private readonly OperationLock $operationLock,
        private readonly JsonResponder $json,
        private readonly Labels $labels,
    ) {}

    /**
     * Get configured repositories and authentication entries
     */
    public function getRepositories(ServerRequestInterface $request): ResponseInterface
    {
        return $this->json->success([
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
            return $this->json->error($this->labels->get('error.repositoryIncomplete'));
        }
        if (!RepositoryRules::isValidName($name)) {
            return $this->json->error($this->labels->get('modal.addRepo.validation.namePattern'), data: ['field' => 'name']);
        }
        if (!in_array($type, RepositoryRules::TYPES, true)) {
            return $this->json->error($this->labels->get('error.repositoryType', implode(', ', RepositoryRules::TYPES)));
        }
        if (!RepositoryRules::isValidUrl($type, $url)) {
            return $this->json->error($this->labels->get('error.repositoryUrl.' . $type), data: ['field' => 'url']);
        }
        $problem = $this->directoryCheck->findProblem($type, $url);
        if ($problem !== null) {
            return $this->json->error($problem, data: ['field' => 'url']);
        }
        // Private repositories look like missing ones without credentials, so this is no reason to refuse it.
        $problem = $input->getBool('force') ? null : $this->remoteCheck->findProblem($type, $url);
        if ($problem !== null) {
            return $this->json->error($this->labels->get('error.repositoryProblem.' . $problem->value), 422, ['field' => 'url', 'canForce' => true]);
        }
        $notice = $this->directoryCheck->isEmpty($type, $url) ? $this->labels->get('modal.addRepo.noPackage.' . $type, $url) : '';

        return $this->changeConfiguration(fn(): ComposerResult => $this->repositoryService->addRepository($name, $type, $url), $notice);
    }

    /**
     * Remove a repository from composer.json
     */
    public function removeRepository(ServerRequestInterface $request): ResponseInterface
    {
        $name = RequestInput::fromBody($request->getParsedBody())->getString('name');
        if ($name === '') {
            return $this->json->error($this->labels->get('modal.addRepo.validation.nameRequired'));
        }

        return $this->changeConfiguration(fn(): ComposerResult => $this->repositoryService->removeRepository($name));
    }

    /**
     * Get configured authentication entries (host + type only, never credentials)
     */
    public function getAuth(ServerRequestInterface $request): ResponseInterface
    {
        return $this->json->success([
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
            return $this->json->error($this->labels->get('error.authIncomplete'));
        }

        if (!RepositoryRules::isValidHost($host)) {
            return $this->json->error($this->labels->get('error.authHost'));
        }

        return $this->changeConfiguration(fn(): ComposerResult => $this->repositoryService->setAuth($type, $host, $credentials));
    }

    /**
     * Ask the server of stored credentials whether it accepts them. Changes nothing.
     */
    public function checkAuth(ServerRequestInterface $request): ResponseInterface
    {
        $input = RequestInput::fromBody($request->getParsedBody());
        $type = AuthType::tryFrom($input->getString('type'));
        $host = $input->getString('host');
        if ($type === null || !RepositoryRules::isValidHost($host)) {
            return $this->json->error($this->labels->get('error.authIncomplete'));
        }

        return $this->json->success(['credentialStatus' => $this->credentialCheck->check($type, $host)->value]);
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
            return $this->json->error($this->labels->get('error.authIncomplete'));
        }

        return $this->changeConfiguration(fn(): ComposerResult => $this->repositoryService->removeAuth($type, $host));
    }

    /**
     * @param callable(): ComposerResult $change
     * @param string $notice Shown if the change succeeded
     */
    private function changeConfiguration(callable $change, string $notice = ''): JsonResponse
    {
        return $this->json->run(function () use ($change, $notice): array {
            $result = $this->operationLock->run($change);

            return [
                'status' => $result->success ? 'ok' : 'error',
                'success' => $result->success,
                'command' => $result->command,
                'output' => $result->output,
                'errorOutput' => $result->errorOutput,
                'notice' => $notice,
            ];
        });
    }
}

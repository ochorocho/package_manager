<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\NullOutput;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Core\Upgrades\ChattyInterface;
use TYPO3\CMS\Core\Upgrades\ConfirmableInterface;
use TYPO3\CMS\Core\Upgrades\Confirmation;
use TYPO3\CMS\Core\Upgrades\UpgradeWizardRegistry;

/**
 * Upgrade wizards of the installed TYPO3 version. Does not run them.
 *
 * @phpstan-type Wizard array{identifier: string, title: string, description: string, question: array{title: string, message: string, confirm: string, deny: string, isRequired: bool}|null}
 */
class UpgradeWizardList
{
    public function __construct(
        private readonly UpgradeWizardRegistry $wizards,
        private readonly Registry $registry,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The same wizards as in the command "upgrade:list"
     *
     * @return list<Wizard>
     */
    public function getOpenWizards(): array
    {
        $openWizards = [];
        foreach ($this->wizards->getUpgradeWizards() as $identifier => $serviceName) {
            if ((bool)$this->registry->get('installUpdate', $serviceName, false)) {
                continue;
            }
            $wizard = $this->wizards->getUpgradeWizard($identifier);
            if ($wizard instanceof ChattyInterface) {
                $wizard->setOutput(new NullOutput());
            }
            try {
                $isOpen = $wizard->updateNecessary();
            } catch (\Throwable $e) {
                $this->logger->error('The upgrade wizard {identifier} could not be checked', ['identifier' => $identifier, 'exception' => $e]);
                $isOpen = true;
            }
            if ($isOpen) {
                $openWizards[] = [
                    'identifier' => $identifier,
                    'title' => $wizard->getTitle(),
                    'description' => $wizard->getDescription(),
                    'question' => $wizard instanceof ConfirmableInterface ? $this->describeQuestion($wizard->getConfirmation()) : null,
                ];
            }
        }

        return $openWizards;
    }

    public function has(string $identifier): bool
    {
        return $this->wizards->hasUpgradeWizard($identifier);
    }

    /**
     * @return array{title: string, message: string, confirm: string, deny: string, isRequired: bool}
     */
    private function describeQuestion(Confirmation $confirmation): array
    {
        return [
            'title' => $confirmation->getTitle(),
            'message' => $confirmation->getMessage(),
            'confirm' => $confirmation->getConfirm(),
            'deny' => $confirmation->getDeny(),
            'isRequired' => $confirmation->isRequired(),
        ];
    }
}

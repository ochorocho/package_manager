<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\NullOutput;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Core\Upgrades\ChattyInterface;
use TYPO3\CMS\Core\Upgrades\UpgradeWizardRegistry;

/**
 * Upgrade wizards of the installed TYPO3 version. Does not run them.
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
     * @return list<string> Titles
     */
    public function getOpenWizards(): array
    {
        $titles = [];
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
                $titles[] = $wizard->getTitle();
            }
        }

        return $titles;
    }
}

<?php

declare(strict_types=1);

namespace Ochorocho\UpgradeWizards;

use TYPO3\CMS\Core\Attribute\UpgradeWizard;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Upgrades\ConfirmableInterface;
use TYPO3\CMS\Core\Upgrades\Confirmation;
use TYPO3\CMS\Core\Upgrades\UpgradeWizardInterface;

/**
 * Has to run in both versions, and leaves a file if the answer is "yes"
 */
#[UpgradeWizard('testWithQuestion')]
final class WizardWithQuestion implements UpgradeWizardInterface, ConfirmableInterface
{
    public function getTitle(): string
    {
        return 'Wizard with a question';
    }

    public function getDescription(): string
    {
        return 'Creates a file in the folder "var"';
    }

    public function executeUpdate(): bool
    {
        return touch(Environment::getVarPath() . '/wizard-was-run');
    }

    public function updateNecessary(): bool
    {
        return true;
    }

    /**
     * @return array<class-string>
     */
    public function getPrerequisites(): array
    {
        return [];
    }

    public function getConfirmation(): Confirmation
    {
        return new Confirmation('Create the file?', 'The default answer is no.', false, 'Yes, create it', 'No, skip it');
    }
}

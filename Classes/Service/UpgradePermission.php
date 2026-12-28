<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\Environment;

/**
 * A major upgrade does not belong on a production system
 */
class UpgradePermission
{
    public function __construct(
        private readonly ExtensionConfiguration $extensionConfiguration,
    ) {}

    public function isGranted(): bool
    {
        if (Environment::getContext()->isDevelopment()) {
            return true;
        }
        try {
            return (bool)$this->extensionConfiguration->get('package_manager', 'allowUpgrade');
        } catch (\Exception) {
            // The setting is not stored yet.
            return false;
        }
    }
}

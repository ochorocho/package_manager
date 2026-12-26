<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Service;

use TYPO3\CMS\Core\Localization\LanguageServiceFactory;

/**
 * Labels of the module in the language of the backend user
 */
class Labels
{
    public function __construct(
        private readonly LanguageServiceFactory $languageServiceFactory,
    ) {}

    public function get(string $identifier, string|int ...$arguments): string
    {
        return (string)$this->languageServiceFactory->createForBackendUser()
            ->translate($identifier, 'package_manager.module', array_values($arguments));
    }
}

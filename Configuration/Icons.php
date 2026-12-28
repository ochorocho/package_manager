<?php

declare(strict_types=1);

use TYPO3\CMS\Core\Imaging\IconProvider\SvgSpriteIconProvider;

return [
    // The sprite provider of the core icons: the colors follow the color scheme.
    'module-package-manager' => [
        'provider' => SvgSpriteIconProvider::class,
        'source' => 'EXT:package_manager/Resources/Public/Icons/module-package-manager.svg',
        'sprite' => 'EXT:package_manager/Resources/Public/Icons/module-package-manager.svg#module-package-manager',
    ],
];

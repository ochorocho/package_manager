<?php

declare(strict_types=1);

use Ochorocho\PackageManager\Controller\ComposerController;
use Ochorocho\PackageManager\Controller\OperationController;
use Ochorocho\PackageManager\Controller\PackageController;
use Ochorocho\PackageManager\Controller\RepositoryController;
use Ochorocho\PackageManager\Controller\UpgradeController;

return [
    'package_manager_installed' => [
        'path' => '/package-manager/installed',
        'target' => PackageController::class . '::getInstalledPackages',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_outdated' => [
        'path' => '/package-manager/outdated',
        'target' => PackageController::class . '::getOutdatedPackages',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_audit' => [
        'path' => '/package-manager/audit',
        'target' => PackageController::class . '::getAudit',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_dependents' => [
        'path' => '/package-manager/dependents',
        'target' => PackageController::class . '::getDependents',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_blockers' => [
        'path' => '/package-manager/blockers',
        'target' => PackageController::class . '::getBlockers',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_search' => [
        'path' => '/package-manager/search',
        'target' => PackageController::class . '::searchPackages',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_require' => [
        'path' => '/package-manager/require',
        'target' => OperationController::class . '::requirePackage',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_update' => [
        'path' => '/package-manager/update',
        'target' => OperationController::class . '::updatePackage',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_remove' => [
        'path' => '/package-manager/remove',
        'target' => OperationController::class . '::removePackage',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_operation' => [
        'path' => '/package-manager/operation',
        'target' => OperationController::class . '::getOperation',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_maintenance' => [
        'path' => '/package-manager/maintenance',
        'target' => OperationController::class . '::maintain',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_diagnose' => [
        'path' => '/package-manager/diagnose',
        'target' => ComposerController::class . '::diagnose',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_licenses' => [
        'path' => '/package-manager/licenses',
        'target' => PackageController::class . '::getLicenses',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_upgrade_readiness' => [
        'path' => '/package-manager/upgrade-readiness',
        'target' => PackageController::class . '::getUpgradeReadiness',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_upgrade' => [
        'path' => '/package-manager/upgrade',
        'target' => UpgradeController::class . '::upgrade',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_upgrade_step' => [
        'path' => '/package-manager/upgrade-step',
        'target' => UpgradeController::class . '::runStep',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_upgrade_state' => [
        'path' => '/package-manager/upgrade-state',
        'target' => UpgradeController::class . '::getState',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_upgrade_finish' => [
        'path' => '/package-manager/upgrade-finish',
        'target' => UpgradeController::class . '::finish',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_composer_info' => [
        'path' => '/package-manager/composer-info',
        'target' => ComposerController::class . '::getComposerInfo',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_composer_checks' => [
        'path' => '/package-manager/composer-checks',
        'target' => ComposerController::class . '::getComposerChecks',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_clear_cache' => [
        'path' => '/package-manager/clear-cache',
        'target' => ComposerController::class . '::clearCache',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_download_composer' => [
        'path' => '/package-manager/download-composer',
        'target' => ComposerController::class . '::downloadComposer',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_package_info' => [
        'path' => '/package-manager/package-info',
        'target' => PackageController::class . '::getPackageInfo',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_dependency_tree' => [
        'path' => '/package-manager/dependency-tree',
        'target' => PackageController::class . '::getDependencyTree',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_suggestions' => [
        'path' => '/package-manager/suggestions',
        'target' => PackageController::class . '::getPackageSuggestions',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_repositories' => [
        'path' => '/package-manager/repositories',
        'target' => RepositoryController::class . '::getRepositories',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_add_repository' => [
        'path' => '/package-manager/add-repository',
        'target' => RepositoryController::class . '::addRepository',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_remove_repository' => [
        'path' => '/package-manager/remove-repository',
        'target' => RepositoryController::class . '::removeRepository',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_auth_list' => [
        'path' => '/package-manager/auth',
        'target' => RepositoryController::class . '::getAuth',
        'methods' => ['GET'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_auth_set' => [
        'path' => '/package-manager/auth/set',
        'target' => RepositoryController::class . '::setAuth',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_auth_check' => [
        'path' => '/package-manager/auth/check',
        'target' => RepositoryController::class . '::checkAuth',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
    'package_manager_auth_remove' => [
        'path' => '/package-manager/auth/remove',
        'target' => RepositoryController::class . '::removeAuth',
        'methods' => ['POST'],
        'inheritAccessFromModule' => 'package_manager',
    ],
];

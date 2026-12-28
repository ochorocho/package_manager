<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Controller;

use Ochorocho\PackageManager\Cli\PhpBinaryProvider;
use Ochorocho\PackageManager\Service\Labels;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Template\Components\ComponentFactory;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Page\PageRenderer;

#[AsController]
readonly class PackageManagerController
{
    /**
     * Icons of the pages, the names are the ones of PAGE_IDS in constants.js
     */
    private const PAGES = [
        'installed' => 'actions-folder',
        'search' => 'actions-search',
        'composer' => 'actions-package',
        'dependencies' => 'actions-pagetree-mount',
        'repositories' => 'actions-database',
    ];

    public function __construct(
        private ModuleTemplateFactory $moduleTemplateFactory,
        private PageRenderer $pageRenderer,
        private PhpBinaryProvider $phpBinaryProvider,
        private ComponentFactory $componentFactory,
        private IconFactory $iconFactory,
        private LanguageServiceFactory $languageServiceFactory,
        private Labels $labels,
    ) {}

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $view = $this->moduleTemplateFactory->create($request);
        // The frontend resolves its labels via `import labels from
        // '~labels/package_manager.module'` (TYPO3 v14 virtual import)
        // — no `addInlineLanguageLabelFile` call needed here.
        $this->pageRenderer->loadJavaScriptModule('@ochorocho/package-manager/package-manager.js');
        $this->pageRenderer->addCssFile('EXT:package_manager/Resources/Public/Css/package-manager.css');

        $docHeader = $view->getDocHeaderComponent();
        // Each page has its own button to load its data again.
        $docHeader->disableAutomaticReloadButton();
        foreach (self::PAGES as $page => $icon) {
            $docHeader->getButtonBar()->addButton(
                $this->componentFactory->createGenericButton()
                    ->setLabel($this->labels->get('page.' . $page))
                    ->setShowLabelText(true)
                    ->setIcon($this->iconFactory->getIcon($icon, IconSize::SMALL))
                    // Enabled by package-manager.js, a click before would be lost.
                    ->setAttributes(['data-package-manager-page' => $page, 'disabled' => 'disabled'])
            );
        }

        $view->assignMultiple([
            'phpBinary' => $this->phpBinaryProvider->get(),
            'locale' => (string)$this->languageServiceFactory->createForBackendUser()->getLocale(),
        ]);

        return $view->renderResponse('PackageManager/Index');
    }
}

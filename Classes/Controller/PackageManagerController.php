<?php

declare(strict_types=1);

namespace Ochorocho\PackageManager\Controller;

use Ochorocho\PackageManager\Cli\PhpBinaryProvider;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Page\PageRenderer;

#[AsController]
readonly class PackageManagerController
{
    public function __construct(
        private ModuleTemplateFactory $moduleTemplateFactory,
        private PageRenderer $pageRenderer,
        private PhpBinaryProvider $phpBinaryProvider,
    ) {}

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $view = $this->moduleTemplateFactory->create($request);
        // The frontend resolves its labels via `import labels from
        // '~labels/package_manager.module'` (TYPO3 v14 virtual import)
        // — no `addInlineLanguageLabelFile` call needed here.
        $this->pageRenderer->loadJavaScriptModule('@ochorocho/package-manager/package-manager.js');
        $this->pageRenderer->addCssFile('EXT:package_manager/Resources/Public/Css/package-manager.css');

        $view->assign('phpBinary', $this->phpBinaryProvider->get());

        return $view->renderResponse('PackageManager/Index');
    }
}

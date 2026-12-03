<?php

declare(strict_types=1);

/*
 * This file is part of the "xima_typo3_content_planner" TYPO3 CMS extension.
 *
 * (c) 2024-2026 Konrad Michalik <hej@konradmichalik.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Xima\XimaTypo3ContentPlanner\Widgets;

use TYPO3\CMS\Core\Page\{JavaScriptModuleInstruction, PageRenderer};
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Dashboard\Widgets\{AdditionalCssInterface, ButtonProviderInterface, JavaScriptInterface, ListDataProviderInterface, WidgetConfigurationInterface, WidgetInterface};
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Utility\Rendering\ViewUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

/**
 * AbstractWidget.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
abstract class AbstractWidget implements WidgetInterface, AdditionalCssInterface, JavaScriptInterface
{
    /**
     * @param array<string, mixed> $buttons
     * @param array<string, mixed> $options
     */
    public function __construct(
        protected readonly WidgetConfigurationInterface $configuration,
        protected readonly ListDataProviderInterface $dataProvider,
        protected readonly ?ButtonProviderInterface $buttonProvider = null,
        protected readonly array $buttons = [],
        protected array $options = [],
    ) {}

    /**
     * @param array<string, mixed> $templateArguments
     */
    final public function render(string $templateFile, array $templateArguments): string
    {
        $pageRenderer = GeneralUtility::makeInstance(PageRenderer::class);
        $pageRenderer->addInlineLanguageLabelFile('EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang.xlf');

        // Widgets are granted through dashboard permissions, independently of Content Planner access.
        if (!PermissionUtility::checkContentStatusVisibility()) {
            return ViewUtility::render('Backend/Widgets/NotAvailable', []);
        }

        return ViewUtility::render($templateFile, $templateArguments);
    }

    abstract public function renderWidgetContent(): string;

    /**
     * @return array<string, mixed>
     */
    final public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @return string[]
     */
    final public function getCssFiles(): array
    {
        return ['EXT:'.Configuration::EXT_KEY.'/Resources/Public/Css/Status.css', 'EXT:'.Configuration::EXT_KEY.'/Resources/Public/Css/Widgets.css', 'EXT:'.Configuration::EXT_KEY.'/Resources/Public/Css/Comments.css'];
    }

    /**
     * @return list<JavaScriptModuleInstruction>
     */
    final public function getJavaScriptModuleInstructions(): array
    {
        return [
            JavaScriptModuleInstruction::create(Configuration::JAVASCRIPT_MODULE_PREFIX.'status-widget.js'),
            JavaScriptModuleInstruction::create(Configuration::JAVASCRIPT_MODULE_PREFIX.'comments-list-modal.js'),
            JavaScriptModuleInstruction::create(Configuration::JAVASCRIPT_MODULE_PREFIX.'comment-mention-card.js'),
        ];
    }
}

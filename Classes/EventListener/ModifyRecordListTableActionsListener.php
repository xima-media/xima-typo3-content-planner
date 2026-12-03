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

namespace Xima\XimaTypo3ContentPlanner\EventListener;

use TYPO3\CMS\Backend\RecordList\Event\ModifyRecordListTableActionsEvent;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Page\PageRenderer;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Service\SelectionBuilder\ListSelectionService;
use Xima\XimaTypo3ContentPlanner\Utility\Rendering\IconUtility;

use function sprintf;

/**
 * ModifyRecordListTableActionsListener.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
#[AsEventListener(identifier: 'xima-typo3-content-planner/backend/modify-record-list-table-actions')]
final readonly class ModifyRecordListTableActionsListener
{
    public function __construct(
        private IconFactory $iconFactory,
        private ListSelectionService $listSelectionService,
        private PageRenderer $pageRenderer,
    ) {}

    public function __invoke(ModifyRecordListTableActionsEvent $event): void
    {
        // The core adds "edit" only if the user may edit records of this table on this page
        if ($event->hasAction('Status') || !$event->hasAction('edit')) {
            return;
        }

        $selectionEntries = $this->listSelectionService->generateBulkSelection($event->getTable());
        if ([] === $selectionEntries) {
            return;
        }

        $label = htmlspecialchars(
            $this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:status'),
            \ENT_QUOTES | \ENT_HTML5,
            'UTF-8',
        );

        $event->setAction(
            sprintf(
                '<div class="btn-group" style="margin-left:10px;"><button type="button" class="btn btn-sm btn-default dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false" title="%1$s" aria-label="%1$s">%2$s</button><ul class="dropdown-menu">%3$s</ul></div>',
                $label,
                $this->iconFactory->getIcon('flag-gray', IconUtility::getDefaultIconSize())->render(),
                implode('', $selectionEntries),
            ),
            'Status',
            '',
            'edit',
        );

        $this->pageRenderer->loadJavaScriptModule(Configuration::JAVASCRIPT_MODULE_PREFIX.'record-list-status.js');
    }

    private function getLanguageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }
}

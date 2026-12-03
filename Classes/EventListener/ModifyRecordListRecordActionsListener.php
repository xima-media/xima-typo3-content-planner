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

use Doctrine\DBAL\Exception;
use TYPO3\CMS\Backend\RecordList\Event\ModifyRecordListRecordActionsEvent;
use TYPO3\CMS\Backend\Template\Components\Buttons\DropDownButton;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Domain\RecordInterface;
use TYPO3\CMS\Core\Imaging\{IconFactory, IconSize};
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Extbase\Persistence\Generic\Exception\NotImplementedException;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Status;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{RecordRepository, StatusRepository};
use Xima\XimaTypo3ContentPlanner\Service\SelectionBuilder\DropDownSelectionService;
use Xima\XimaTypo3ContentPlanner\Utility\Compatibility\{ComponentFactoryUtility, VersionUtility};
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

use function constant;
use function count;
use function is_array;

/**
 * ModifyRecordListRecordActionsListener.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
#[AsEventListener(identifier: 'xima-typo3-content-planner/backend/modify-record-list-record-actions')]
final readonly class ModifyRecordListRecordActionsListener
{
    public function __construct(
        private IconFactory $iconFactory,
        private StatusRepository $statusRepository,
        private RecordRepository $recordRepository,
        private DropDownSelectionService $dropDownSelectionService,
    ) {}

    /**
     * @throws NotImplementedException
     * @throws Exception
     * @throws \Exception
     */
    public function __invoke(ModifyRecordListRecordActionsEvent $event): void
    {
        if (!PermissionUtility::checkContentStatusVisibility()) {
            return;
        }
        // TYPO3 v13/v14 compatibility: In v14 getRecord() returns RecordInterface, in v13 it returns array
        $table = $event->getRecord() instanceof RecordInterface ? $event->getRecord()->getMainType() : $event->getTable();

        if (!ExtensionUtility::isRegisteredRecordTable($table) || $event->hasAction('Status')) {
            return;
        }

        $allStatus = $this->statusRepository->findAll();
        if (0 === count($allStatus)) {
            return;
        }

        // TYPO3 v13/v14 compatibility: In v14 getRecord() returns RecordInterface, in v13 it returns array
        $uid = $event->getRecord() instanceof RecordInterface ? $event->getRecord()->getUid() : $event->getRecord()['uid'];

        // ToDo: this is necessary cause the status is not in the record, pls check tca for this
        $record = $this->recordRepository->findByUid($table, $uid, true);
        if (!is_array($record)) {
            return;
        }

        // Reuse the record already loaded above instead of a second lookup inside generateSelection().
        $actionsToAdd = $this->dropDownSelectionService->generateSelection($table, $uid, $record);
        if (!is_array($actionsToAdd)) {
            return;
        }

        $dropDownButton = $this->createDropDownButton($record);
        foreach ($actionsToAdd as $actionToAdd) {
            $dropDownButton->addItem($actionToAdd);
        }

        $this->setStatusAction($event, $dropDownButton);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function createDropDownButton(array $record): DropDownButton
    {
        $status = $this->statusRepository->findByUid($record[Configuration::FIELD_STATUS]);

        $label = $status instanceof Status
            ? $status->getTitle()
            : $this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:status.set');
        $icon = $status instanceof Status ? $status->getColoredIcon() : 'flag-gray';

        // The status name is the button text and so its accessible name. The grey flag marks
        // "no status", which Status.css mutes.
        return ComponentFactoryUtility::createDropDownButton()
            ->setLabel($label)
            ->setShowLabelText(true)
            ->setIcon($this->iconFactory->getIcon($icon, IconSize::SMALL));
    }

    private function setStatusAction(ModifyRecordListRecordActionsEvent $event, DropDownButton $dropDownButton): void
    {
        // ActionGroup::primary is v14-only; resolve via constant() at runtime
        // so PHPStan does not need to know the v14 enum when analysing v13.
        $primaryGroup = VersionUtility::is14OrHigher()
            ? constant('TYPO3\\CMS\\Backend\\Template\\Components\\ActionGroup::primary')
            : 'primary';

        $event->setAction(
            VersionUtility::is14OrHigher() ? $dropDownButton : $dropDownButton->render(),
            'Status',
            $primaryGroup,
            'delete',
        );
    }

    private function getLanguageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }
}

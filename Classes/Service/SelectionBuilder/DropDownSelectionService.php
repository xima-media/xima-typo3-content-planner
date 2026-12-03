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

namespace Xima\XimaTypo3ContentPlanner\Service\SelectionBuilder;

use Doctrine\DBAL\Exception;
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Core\Imaging\IconFactory;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Status;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{BackendUserRepository, CommentRepository, FolderStatusRepository, RecordRepository, StatusRepository};
use Xima\XimaTypo3ContentPlanner\Manager\StatusSelectionManager;
use Xima\XimaTypo3ContentPlanner\Utility\Compatibility\ComponentFactoryUtility;
use Xima\XimaTypo3ContentPlanner\Utility\PlannerUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Rendering\IconUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Routing\UrlUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

/**
 * DropDownSelectionService.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class DropDownSelectionService extends AbstractSelectionService implements SelectionInterface
{
    public function __construct(
        StatusRepository $statusRepository,
        RecordRepository $recordRepository,
        StatusSelectionManager $statusSelectionManager,
        SelectionUriBuilder $selectionUriBuilder,
        CommentRepository $commentRepository,
        private readonly BackendUserRepository $backendUserRepository,
        private readonly IconFactory $iconFactory,
        FolderStatusRepository $folderStatusRepository,
    ) {
        parent::__construct($statusRepository, $recordRepository, $statusSelectionManager, $commentRepository, $selectionUriBuilder, $folderStatusRepository);
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     *
     * @return array<string, mixed>
     */
    public function addHeaderItemToSelection(array $selectionEntriesToAdd): array
    {
        $title = $this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:status');

        $headerItem = ComponentFactoryUtility::createDropDownHeader()
            ->setLabel($title);
        $selectionEntriesToAdd['header'] = $headerItem;
        $selectionEntriesToAdd['headerDivider'] = ComponentFactoryUtility::createDropDownDivider();

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string|int, mixed>       $selectionEntriesToAdd
     * @param array<int>|int|null            $uid
     * @param array<string, mixed>|bool|null $record
     *
     * @return array<string|int, mixed>
     *
     * @throws RouteNotFoundException
     */
    public function addStatusItemToSelection(array $selectionEntriesToAdd, Status $status, Status|int|null $currentStatus = null, ?string $table = null, array|int|null $uid = null, array|bool|null $record = null): array
    {
        if ($this->compareStatus($status, $currentStatus)) {
            return $selectionEntriesToAdd;
        }
        $statusDropDownItem = ComponentFactoryUtility::createDropDownItem()
            ->setLabel($status->getTitle())
            ->setIcon($this->iconFactory->getIcon($status->getColoredIcon()))
            ->setAttributes(['data-content-planner-status-change' => 'true'])
            ->setHref($this->buildUriForStatusChange($table, $uid, $status)->__toString());
        $selectionEntriesToAdd[(string) $status->getUid()] = $statusDropDownItem;

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     *
     * @return array<string, mixed>
     */
    public function addDividerItemToSelection(array $selectionEntriesToAdd, ?string $additionalPostIdentifier = null): array
    {
        $selectionEntriesToAdd['divider'.($additionalPostIdentifier ?? '')] = ComponentFactoryUtility::createDropDownDivider();

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed>           $selectionEntriesToAdd
     * @param array<int, int>|int|null       $uid
     * @param array<string, mixed>|bool|null $record
     *
     * @return array<string, mixed>
     *
     * @throws RouteNotFoundException
     */
    public function addStatusResetItemToSelection(array $selectionEntriesToAdd, ?string $table = null, array|int|null $uid = null, array|bool|null $record = null): array
    {
        $statusDropDownItem = ComponentFactoryUtility::createDropDownItem()
            ->setLabel($this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:reset'))
            ->setIcon(IconUtility::withInlineMarkup($this->iconFactory->getIcon('content-planner-x')))
            ->setAttributes(['data-content-planner-status-change' => 'true', 'data-content-planner-status-reset' => 'true'])
            ->setHref($this->buildUriForStatusChange($table, $uid, null)->__toString());
        $selectionEntriesToAdd['reset'] = $statusDropDownItem;

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     * @throws RouteNotFoundException
     */
    public function addAssigneeItemToSelection(array $selectionEntriesToAdd, array $record, string $table, int $uid): array
    {
        $currentAssignee = (int) $record[Configuration::FIELD_ASSIGNEE];
        $username = $this->backendUserRepository->getUsernameByUid($currentAssignee);
        $label = '' !== $username
            ? $username
            : $this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:header.unassigned');

        $assigneeDropDownItem = ComponentFactoryUtility::createDropDownItem()
            ->setLabel($label)
            ->setIcon(IconUtility::withInlineMarkup($this->iconFactory->getIcon('content-planner-user-circle')))
            ->setAttributes(['data-id' => $uid, 'data-table' => $table, 'data-current-assignee' => $currentAssignee, 'data-content-planner-assignees' => true, 'data-force-ajax-url' => true]) // @phpstan-ignore argument.type (true is cast to "1" when rendered, the PHPDoc allows strings only)
            ->setHref(UrlUtility::getContentStatusPropertiesEditUrl($table, $uid));
        $selectionEntriesToAdd['assignee'] = $assigneeDropDownItem;

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     * @throws RouteNotFoundException
     */
    public function addCommentsItemToSelection(array $selectionEntriesToAdd, array $record, string $table, int $uid): array
    {
        $commentsLabel = PlannerUtility::hasComments($record)
            ? $this->commentRepository->countAllByRecord($record['uid'], $table).' '
            : '';

        $commentsDropDownItem = ComponentFactoryUtility::createDropDownItem()
            ->setLabel($commentsLabel.$this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:comments'))
            ->setIcon(IconUtility::withInlineMarkup($this->iconFactory->getIcon('content-planner-message-circle')))
            ->setAttributes(['data-id' => $uid, 'data-table' => $table, 'data-new-comment-uri' => PermissionUtility::canCreateComment() ? UrlUtility::getNewCommentUrl($table, $uid) : '', 'data-edit-uri' => UrlUtility::getContentStatusPropertiesEditUrl($table, $uid), 'data-content-planner-comments' => true, 'data-force-ajax-url' => true]) // @phpstan-ignore argument.type (true is cast to "1" when rendered, the PHPDoc allows strings only)
            ->setHref(UrlUtility::getContentStatusPropertiesEditUrl($table, $uid));
        $selectionEntriesToAdd['comments'] = $commentsDropDownItem;

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     *
     * @throws RouteNotFoundException
     */
    public function addCommentsTodoItemToSelection(array $selectionEntriesToAdd, array $record, string $table, int $uid): array
    {
        $todoTotal = $this->getCommentsTodoTotal($record, $table);
        if (0 === $todoTotal) {
            return $selectionEntriesToAdd;
        }

        $todoResolved = $this->getCommentsTodoResolved($record, $table);
        $commentsDropDownItem = ComponentFactoryUtility::createDropDownItem()
            ->setLabel("$todoResolved/$todoTotal ".$this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:comments.todo'))
            ->setIcon(IconUtility::withInlineMarkup($this->iconFactory->getIcon('content-planner-checkbox')))
            ->setAttributes(['data-id' => $uid, 'data-table' => $table, 'data-new-comment-uri' => PermissionUtility::canCreateComment() ? UrlUtility::getNewCommentUrl($table, $uid) : '', 'data-edit-uri' => UrlUtility::getContentStatusPropertiesEditUrl($table, $uid), 'data-content-planner-comments' => true, 'data-force-ajax-url' => true]) // @phpstan-ignore argument.type (true is cast to "1" when rendered, the PHPDoc allows strings only)
            ->setHref(UrlUtility::getContentStatusPropertiesEditUrl($table, $uid));
        $selectionEntriesToAdd['commentsTodo'] = $commentsDropDownItem;

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<int|string, mixed> $selectionEntriesToAdd
     *
     * @return array<int|string, mixed>
     *
     * @throws RouteNotFoundException
     */
    public function addFolderStatusItemToSelection(array $selectionEntriesToAdd, Status $status, ?int $currentStatus, string $combinedIdentifier): array
    {
        if (null !== $currentStatus && $status->getUid() === $currentStatus) {
            return $selectionEntriesToAdd;
        }

        $statusDropDownItem = ComponentFactoryUtility::createDropDownItem()
            ->setLabel($status->getTitle())
            ->setIcon($this->iconFactory->getIcon($status->getColoredIcon()))
            ->setAttributes(['data-content-planner-status-change' => 'true'])
            ->setHref($this->buildUriForFolderStatusChange($combinedIdentifier, $status)->__toString());
        $selectionEntriesToAdd[(string) $status->getUid()] = $statusDropDownItem;

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     *
     * @return array<string, mixed>
     *
     * @throws RouteNotFoundException
     */
    public function addFolderStatusResetItemToSelection(array $selectionEntriesToAdd, string $combinedIdentifier): array
    {
        $statusDropDownItem = ComponentFactoryUtility::createDropDownItem()
            ->setLabel($this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:reset'))
            ->setIcon(IconUtility::withInlineMarkup($this->iconFactory->getIcon('content-planner-x')))
            ->setAttributes(['data-content-planner-status-change' => 'true', 'data-content-planner-status-reset' => 'true'])
            ->setHref($this->buildUriForFolderStatusChange($combinedIdentifier, null)->__toString());
        $selectionEntriesToAdd['reset'] = $statusDropDownItem;

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     * @param array<string, mixed> $folderRecord
     *
     * @return array<string, mixed>
     *
     * @throws RouteNotFoundException|Exception
     */
    public function addFolderAssigneeItemToSelection(array $selectionEntriesToAdd, array $folderRecord, string $combinedIdentifier): array
    {
        $table = Configuration::TABLE_FOLDER;
        $uid = (int) $folderRecord['uid'];
        $currentAssignee = (int) ($folderRecord[Configuration::FIELD_ASSIGNEE] ?? 0);

        $username = $this->backendUserRepository->getUsernameByUid($currentAssignee);
        $label = '' !== $username
            ? $username
            : $this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:header.unassigned');

        $assigneeDropDownItem = ComponentFactoryUtility::createDropDownItem()
            ->setLabel($label)
            ->setIcon(IconUtility::withInlineMarkup($this->iconFactory->getIcon('content-planner-user-circle')))
            ->setAttributes(['data-id' => $uid, 'data-table' => $table, 'data-current-assignee' => $currentAssignee, 'data-content-planner-assignees' => true, 'data-force-ajax-url' => true]) // @phpstan-ignore argument.type (true is cast to "1" when rendered, the PHPDoc allows strings only)
            ->setHref(UrlUtility::getContentStatusPropertiesEditUrl($table, $uid));
        $selectionEntriesToAdd['assignee'] = $assigneeDropDownItem;

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     * @param array<string, mixed> $folderRecord
     *
     * @return array<string, mixed>
     *
     * @throws RouteNotFoundException|Exception
     */
    public function addFolderCommentsItemToSelection(array $selectionEntriesToAdd, array $folderRecord, string $combinedIdentifier): array
    {
        $table = Configuration::TABLE_FOLDER;
        $uid = (int) $folderRecord['uid'];

        $commentsLabel = PlannerUtility::hasComments($folderRecord)
            ? $this->commentRepository->countAllByRecord($uid, $table).' '
            : '';

        $commentsDropDownItem = ComponentFactoryUtility::createDropDownItem()
            ->setLabel($commentsLabel.$this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:comments'))
            ->setIcon(IconUtility::withInlineMarkup($this->iconFactory->getIcon('content-planner-message-circle')))
            ->setAttributes(['data-id' => $uid, 'data-table' => $table, 'data-new-comment-uri' => PermissionUtility::canCreateComment() ? UrlUtility::getNewCommentUrl($table, $uid) : '', 'data-edit-uri' => UrlUtility::getContentStatusPropertiesEditUrl($table, $uid), 'data-content-planner-comments' => true, 'data-force-ajax-url' => true]) // @phpstan-ignore argument.type (true is cast to "1" when rendered, the PHPDoc allows strings only)
            ->setHref(UrlUtility::getContentStatusPropertiesEditUrl($table, $uid));
        $selectionEntriesToAdd['comments'] = $commentsDropDownItem;

        return $selectionEntriesToAdd;
    }
}

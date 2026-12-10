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
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Status;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{BackendUserRepository, CommentRepository, FolderStatusRepository, RecordRepository, StatusRepository};
use Xima\XimaTypo3ContentPlanner\Manager\StatusSelectionManager;
use Xima\XimaTypo3ContentPlanner\Utility\PlannerUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Rendering\IconUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Routing\UrlUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

use function implode;
use function sprintf;

/**
 * ListSelectionService.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class ListSelectionService extends AbstractSelectionService implements SelectionInterface
{
    private const BULK_STATUS_ACTION = 'contentPlannerStatus';

    public function __construct(
        StatusRepository $statusRepository,
        RecordRepository $recordRepository,
        StatusSelectionManager $statusSelectionManager,
        SelectionUriBuilder $selectionUriBuilder,
        CommentRepository $commentRepository,
        FolderStatusRepository $folderStatusRepository,
        private readonly IconFactory $iconFactory,
        private readonly BackendUserRepository $backendUserRepository,
    ) {
        parent::__construct($statusRepository, $recordRepository, $statusSelectionManager, $commentRepository, $selectionUriBuilder, $folderStatusRepository);
    }

    /**
     * Entries for the multi-record selection bar of the record list. They carry no
     * record uids, the browser collects the checked rows (record-list-status.js).
     *
     * @return array<int|string, string>
     */
    public function generateBulkSelection(string $table): array
    {
        if (!$this->shouldGenerateSelection($table)) {
            return [];
        }

        $allStatus = $this->statusRepository->findAll();
        if ([] === $allStatus) {
            return [];
        }

        $selectionEntriesToAdd = [];
        foreach ($this->filterAllowedStatuses($allStatus) as $status) {
            $selectionEntriesToAdd[(string) $status->getUid()] = $this->renderBulkStatusItem($table, $status->getUid(), $status->getColoredIcon(), $status->getTitle());
        }

        if (PermissionUtility::canUnsetStatus()) {
            if ([] !== $selectionEntriesToAdd) {
                $selectionEntriesToAdd['divider'] = '<li><hr class="dropdown-divider"></li>';
            }
            $resetLabel = $this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:reset');
            $selectionEntriesToAdd['reset'] = $this->renderBulkStatusItem($table, 0, 'content-planner-x', $resetLabel);
        }

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     *
     * @return array<string, mixed>
     */
    public function addHeaderItemToSelection(array $selectionEntriesToAdd): array
    {
        $title = $this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:status');

        $selectionEntriesToAdd['header'] = sprintf(
            '<li><h6 class="dropdown-header"><strong>%s</strong></h6></li>',
            htmlspecialchars($title, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'),
        );
        $selectionEntriesToAdd['headerDivider'] = '<li><hr class="dropdown-divider"></li>';

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string|int, mixed>       $selectionEntriesToAdd
     * @param array<int>|int|null            $uid
     * @param array<string, mixed>|bool|null $record
     *
     * @return array<string|int, mixed>
     */
    public function addStatusItemToSelection(array $selectionEntriesToAdd, Status $status, Status|int|null $currentStatus = null, ?string $table = null, array|int|null $uid = null, array|bool|null $record = null): array
    {
        if ($this->compareStatus($status, $currentStatus)) {
            return $selectionEntriesToAdd;
        }

        $icon = $this->iconFactory->getIcon($status->getColoredIcon(), IconUtility::getDefaultIconSize())->render();
        $attributes = $this->renderAttributes($this->statusChangeAttributes($table, $uid, $status));
        $title = htmlspecialchars($status->getTitle(), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        $selectionEntriesToAdd[(string) $status->getUid()] = sprintf(
            '<li><button type="button" class="dropdown-item" %s>%s %s</button></li>',
            $attributes,
            $icon,
            $title,
        );

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     *
     * @return array<string, mixed>
     */
    public function addDividerItemToSelection(array $selectionEntriesToAdd, ?string $additionalPostIdentifier = null): array
    {
        $selectionEntriesToAdd['divider'.($additionalPostIdentifier ?? '')] = '<li><hr class="dropdown-divider"></li>';

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed>           $selectionEntriesToAdd
     * @param array<int, int>|int|null       $uid
     * @param array<string, mixed>|bool|null $record
     *
     * @return array<string, mixed>
     */
    public function addStatusResetItemToSelection(array $selectionEntriesToAdd, ?string $table = null, array|int|null $uid = null, array|bool|null $record = null): array
    {
        $icon = $this->iconFactory->getIcon('content-planner-x', IconUtility::getDefaultIconSize())->render('inline');
        $attributes = $this->renderAttributes($this->statusChangeAttributes($table, $uid, null));
        $title = htmlspecialchars($this->getLanguageService()->sL('LLL:EXT:xima_typo3_content_planner/Resources/Private/Language/locallang_be.xlf:reset'), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        $selectionEntriesToAdd['reset'] = sprintf(
            '<li><button type="button" class="dropdown-item" %s>%s %s</button></li>',
            $attributes,
            $icon,
            $title,
        );

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     * @param array<string, mixed> $record
     *
     * @return array<string, mixed>
     *
     * @throws Exception|RouteNotFoundException
     */
    public function addAssigneeItemToSelection(array $selectionEntriesToAdd, array $record, string $table, int $uid): array
    {
        $currentAssignee = (int) $record[Configuration::FIELD_ASSIGNEE];
        $username = $this->backendUserRepository->getUsernameByUid($currentAssignee);
        $label = '' !== $username
            ? $username
            : $this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:header.unassigned');

        $icon = $this->iconFactory->getIcon('content-planner-user-circle', IconUtility::getDefaultIconSize())->render('inline');
        $href = UrlUtility::getContentStatusPropertiesEditUrl($table, $uid);
        $escapedHref = htmlspecialchars($href, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $escapedLabel = htmlspecialchars($label, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        $selectionEntriesToAdd['assignee'] = sprintf(
            '<li><a class="dropdown-item" href="%s" data-content-planner-assignees="true" data-force-ajax-url="true" data-table="%s" data-id="%d" data-current-assignee="%d">%s %s</a></li>',
            $escapedHref,
            $table,
            $uid,
            $currentAssignee,
            $icon,
            $escapedLabel,
        );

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
    public function addCommentsItemToSelection(array $selectionEntriesToAdd, array $record, string $table, int $uid): array
    {
        $commentsCount = PlannerUtility::hasComments($record) ? (int) $record[Configuration::FIELD_COMMENTS] : 0;

        $icon = $this->iconFactory->getIcon('content-planner-message-circle', IconUtility::getDefaultIconSize())->render('inline');
        $href = UrlUtility::getContentStatusPropertiesEditUrl($table, $uid);
        $label = ($commentsCount > 0 ? $commentsCount.' ' : '').$this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:comments');
        $escapedHref = htmlspecialchars($href, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $newCommentUri = PermissionUtility::canCreateComment()
            ? htmlspecialchars(UrlUtility::getNewCommentUrl($table, $uid), \ENT_QUOTES | \ENT_HTML5, 'UTF-8')
            : '';
        $escapedLabel = htmlspecialchars($label, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        $selectionEntriesToAdd['comments'] = sprintf(
            '<li><a class="dropdown-item" href="%s" data-content-planner-comments="true" data-force-ajax-url="true" data-table="%s" data-id="%d" data-new-comment-uri="%s" data-edit-uri="%s">%s %s</a></li>',
            $escapedHref,
            $table,
            $uid,
            $newCommentUri,
            $escapedHref,
            $icon,
            $escapedLabel,
        );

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
        $icon = $this->iconFactory->getIcon('content-planner-checkbox', IconUtility::getDefaultIconSize())->render('inline');
        $href = UrlUtility::getContentStatusPropertiesEditUrl($table, $uid);
        $label = "$todoResolved/$todoTotal ".$this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:comments.todo');
        $escapedHref = htmlspecialchars($href, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $newCommentUri = PermissionUtility::canCreateComment()
            ? htmlspecialchars(UrlUtility::getNewCommentUrl($table, $uid), \ENT_QUOTES | \ENT_HTML5, 'UTF-8')
            : '';
        $escapedLabel = htmlspecialchars($label, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        $selectionEntriesToAdd['commentsTodo'] = sprintf(
            '<li><a class="dropdown-item" href="%s" data-content-planner-comments="true" data-force-ajax-url="true" data-table="%s" data-id="%d" data-new-comment-uri="%s" data-edit-uri="%s">%s %s</a></li>',
            $escapedHref,
            $table,
            $uid,
            $newCommentUri,
            $escapedHref,
            $icon,
            $escapedLabel,
        );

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

        $icon = $this->iconFactory->getIcon($status->getColoredIcon(), IconUtility::getDefaultIconSize())->render();
        $href = $this->buildUriForFolderStatusChange($combinedIdentifier, $status)->__toString();
        $title = htmlspecialchars($status->getTitle(), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        $selectionEntriesToAdd[(string) $status->getUid()] = sprintf(
            '<li><a class="dropdown-item" href="%s" data-content-planner-status-change="true">%s %s</a></li>',
            $href,
            $icon,
            $title,
        );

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
        $icon = $this->iconFactory->getIcon('content-planner-x', IconUtility::getDefaultIconSize())->render('inline');
        $href = $this->buildUriForFolderStatusChange($combinedIdentifier, null)->__toString();
        $title = htmlspecialchars($this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:reset'), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        $selectionEntriesToAdd['reset'] = sprintf(
            '<li><a class="dropdown-item" href="%s" data-content-planner-status-change="true" data-content-planner-status-reset="true">%s %s</a></li>',
            $href,
            $icon,
            $title,
        );

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     * @param array<string, mixed> $folderRecord
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     * @throws RouteNotFoundException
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

        $icon = $this->iconFactory->getIcon('content-planner-user-circle', IconUtility::getDefaultIconSize())->render('inline');
        $href = UrlUtility::getContentStatusPropertiesEditUrl($table, $uid);
        $escapedHref = htmlspecialchars($href, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $escapedLabel = htmlspecialchars($label, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        $selectionEntriesToAdd['assignee'] = sprintf(
            '<li><a class="dropdown-item" href="%s" data-content-planner-assignees="true" data-force-ajax-url="true" data-table="%s" data-id="%d" data-current-assignee="%d">%s %s</a></li>',
            $escapedHref,
            $table,
            $uid,
            $currentAssignee,
            $icon,
            $escapedLabel,
        );

        return $selectionEntriesToAdd;
    }

    /**
     * @param array<string, mixed> $selectionEntriesToAdd
     * @param array<string, mixed> $folderRecord
     *
     * @return array<string, mixed>
     *
     * @throws RouteNotFoundException
     * @throws Exception
     */
    public function addFolderCommentsItemToSelection(array $selectionEntriesToAdd, array $folderRecord, string $combinedIdentifier): array
    {
        $table = Configuration::TABLE_FOLDER;
        $uid = (int) $folderRecord['uid'];

        $commentsCount = PlannerUtility::hasComments($folderRecord) ? $this->commentRepository->countAllByRecord($uid, $table) : 0;

        $icon = $this->iconFactory->getIcon('content-planner-message-circle', IconUtility::getDefaultIconSize())->render('inline');
        $href = UrlUtility::getContentStatusPropertiesEditUrl($table, $uid);
        $label = ($commentsCount > 0 ? $commentsCount.' ' : '').$this->getLanguageService()->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:comments');
        $newCommentUri = PermissionUtility::canCreateComment()
            ? htmlspecialchars(UrlUtility::getNewCommentUrl($table, $uid), \ENT_QUOTES | \ENT_HTML5, 'UTF-8')
            : '';
        $editUri = htmlspecialchars($href, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $escapedLabel = htmlspecialchars($label, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        $selectionEntriesToAdd['comments'] = sprintf(
            '<li><a class="dropdown-item" href="%s" data-content-planner-comments="true" data-force-ajax-url="true" data-table="%s" data-id="%d" data-new-comment-uri="%s" data-edit-uri="%s">%s %s</a></li>',
            $href,
            $table,
            $uid,
            $newCommentUri,
            $editUri,
            $icon,
            $escapedLabel,
        );

        return $selectionEntriesToAdd;
    }

    private function renderBulkStatusItem(string $table, int $statusUid, string $iconIdentifier, string $label): string
    {
        $configuration = [
            'idField' => 'uid',
            'tableName' => $table,
            'status' => $statusUid,
        ];

        return sprintf(
            '<li><button type="button" class="dropdown-item dropdown-item-spaced" data-multi-record-selection-action="%s" data-multi-record-selection-action-config="%s">%s %s</button></li>',
            self::BULK_STATUS_ACTION,
            GeneralUtility::jsonEncodeForHtmlAttribute($configuration),
            $this->iconFactory->getIcon($iconIdentifier, IconUtility::getDefaultIconSize())->render(),
            htmlspecialchars($label, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'),
        );
    }

    /**
     * @param array<string, string> $attributes
     */
    private function renderAttributes(array $attributes): string
    {
        $rendered = [];
        foreach ($attributes as $name => $value) {
            $rendered[] = $name.'="'.htmlspecialchars($value, \ENT_QUOTES | \ENT_HTML5, 'UTF-8').'"';
        }

        return implode(' ', $rendered);
    }
}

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

namespace Xima\XimaTypo3ContentPlanner\Hooks;

use Doctrine\DBAL\Exception;
use DOMDocument;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\SysLog\Action\Database as SystemLogDatabaseAction;
use TYPO3\CMS\Core\SysLog\Error as SystemLogErrorClassification;
use TYPO3\CMS\Core\Utility\{GeneralUtility, MathUtility};
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{CommentRepository, RecordRepository};
use Xima\XimaTypo3ContentPlanner\Event\{CommentCreatedEvent, CommentResolvedEvent};
use Xima\XimaTypo3ContentPlanner\Manager\{StatusChangeManager, StatusDefaultManager};
use Xima\XimaTypo3ContentPlanner\Service\Notification\ContentChangeNotificationService;
use Xima\XimaTypo3ContentPlanner\Service\RecordStateService;
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\{CommentCreationGuard, PermissionUtility};

use function array_key_exists;
use function is_array;
use function is_string;
use function strlen;

/**
 * DataHandlerHook.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final readonly class DataHandlerHook // @phpstan-ignore complexity.classLike (all DataHandler hooks of the extension live in one class, splitting it is a separate refactoring)
{
    private const COMMENT_ORIGIN_FIELDS = ['author', 'foreign_table', 'foreign_uid', 'parent_uid'];

    public function __construct(
        private FrontendInterface $cache,
        private StatusChangeManager $statusChangeManager,
        private RecordRepository $recordRepository,
        private CommentRepository $commentRepository,
        private EventDispatcherInterface $eventDispatcher,
        private StatusDefaultManager $statusDefaultManager,
        private ContentChangeNotificationService $contentChangeNotificationService,
        private LiveStatusWriter $liveStatusWriter,
        private Context $context,
        private RecordStateService $recordStateService,
    ) {}

    /**
     * Hook: processDatamap_preProcessFieldArray.
     *
     * Setting $incomingFieldArray to null makes the core skip the record: it is neither written
     * nor given an id, so a reference to it from an inline field resolves to nothing.
     *
     * @param array<string, mixed> $incomingFieldArray
     *
     * @param-out array<string, mixed>|null $incomingFieldArray
     *
     * @param string     $table
     * @param string|int $id
     *
     * @throws Exception
     */
    public function processDatamap_preProcessFieldArray(&$incomingFieldArray, $table, $id, DataHandler $dataHandler): void
    {
        if (Configuration::TABLE_COMMENT === $table) {
            $incomingFieldArray = $this->processCommentFields($incomingFieldArray, $id, $dataHandler);
            if (null === $incomingFieldArray) {
                return;
            }
        }

        // The inline comments field of a record, not a comment row: its list is filtered, see below.
        // Keyed on the field instead of the registered tables, so a table without registration is covered too.
        if (isset($GLOBALS['TCA'][$table]['columns'][Configuration::FIELD_COMMENTS])) {
            $incomingFieldArray = $this->dropForeignInlineComments($incomingFieldArray, $table, $id, $dataHandler);
        }

        if (!MathUtility::canBeInterpretedAsInteger($id)) {
            return;
        }

        if (ExtensionUtility::isRegisteredRecordTable($table)) {
            $incomingFieldArray = $this->statusChangeManager->processContentPlannerFields($incomingFieldArray, $table, (int) $id);
        }
    }

    /**
     * Hook: processCmdmap_deleteAction.
     *
     * The only place that can veto a delete: the core iterates over a copy of the cmdmap, so
     * removing a command from it has no effect, while a record flagged as deleted is skipped.
     * Only explicit comment deletes are checked. The core also lands here when it cascades the
     * delete of a tracked record to its inline comments, and that delete is already authorized.
     *
     * @param array<string, mixed> $record
     */
    public function processCmdmap_deleteAction(string $table, int $id, array $record, bool &$recordWasDeleted, DataHandler $dataHandler): void
    {
        if (Configuration::TABLE_COMMENT === $table
            && isset($dataHandler->cmdmap[Configuration::TABLE_COMMENT][$id]['delete'])
            && $this->denyCommentDeletion($id, $record, $dataHandler)
        ) {
            $recordWasDeleted = true;
        }
    }

    /**
     * Hook: processCmdmap_postProcess.
     *
     * The cascades are raw writes the DataHandler cannot roll back, so they only run once the
     * record is really gone: a denied delete leaves the row, a workspace delete only adds a
     * placeholder and leaves the live row.
     */
    public function processCmdmap_postProcess(string $command, string $table, string|int $id, mixed $value, DataHandler $dataHandler): void
    {
        $this->notifyContentChangeOnPublish($command, $table, $id, $value);

        if ('undelete' === $command && MathUtility::canBeInterpretedAsInteger($id)) {
            $this->recordStateService->sync($table, (int) $id);

            return;
        }

        if ('delete' !== $command || !MathUtility::canBeInterpretedAsInteger($id)) {
            return;
        }

        if (null !== BackendUtility::getRecord($table, (int) $id)) {
            return;
        }

        if (ExtensionUtility::isRegisteredRecordTable($table)) {
            $this->commentRepository->deleteAllCommentsByRecord((int) $id, $table);
            $this->recordStateService->forget($table, (int) $id);
        }

        if (Configuration::TABLE_STATUS === $table) {
            foreach (ExtensionUtility::getRecordTables() as $recordTable) {
                $this->recordStateService->clearStatus($recordTable, (int) $id);
            }
        }

        if (Configuration::TABLE_COMMENT === $table) {
            $this->commentRepository->deleteRepliesByParentUid((int) $id);
        }
    }

    /**
     * Hook: processDatamap_beforeStart.
     */
    public function processDatamap_beforeStart(DataHandler $dataHandler): void
    {
        $this->liveStatusWriter->defer($dataHandler);
    }

    /**
     * Hook: processDatamap_afterAllOperations. Writes the statuses {@see LiveStatusWriter} took
     * out of a workspace save to the live records.
     */
    public function processDatamap_afterAllOperations(DataHandler $dataHandler): void
    {
        $this->liveStatusWriter->apply();
    }

    /**
     * Hook: processDatamap_afterDatabaseOperations.
     *
     * @param string               $status
     * @param string               $table
     * @param string|int           $id
     * @param array<string, mixed> $fieldArray
     *
     * @throws Exception
     */
    public function processDatamap_afterDatabaseOperations($status, $table, $id, $fieldArray, DataHandler $dataHandler): void
    {
        if (Configuration::TABLE_COMMENT === $table) {
            $this->dispatchCommentEvents($status, $id, $fieldArray, $dataHandler);
            $this->updateCommentCountRelation($status, $id, $fieldArray, $dataHandler);
        }

        if (Configuration::TABLE_STATUS === $table) {
            $this->statusDefaultManager->enforceUniqueDefaultAfterSave($id, $fieldArray, $dataHandler);
        }

        // Only reached for records the core has authorized, and $fieldArray holds just the fields it changed. In a workspace the core
        // passes the id of the versioned record, while the side effects were collected under the live id.
        if ('update' === $status && MathUtility::canBeInterpretedAsInteger($id) && ExtensionUtility::isRegisteredRecordTable($table)) {
            $liveUid = BackendUtility::getLiveVersionIdOfRecord($table, (int) $id) ?? (int) $id;
            $this->recordStateService->mirror($table, $liveUid, $fieldArray);
            $this->statusChangeManager->applyStatusChangeSideEffects($table, $liveUid, $fieldArray);
        }

        if ('new' === $status && ExtensionUtility::isRegisteredRecordTable($table)) {
            $newUid = $dataHandler->substNEWwithIDs[$id] ?? null;
            if (MathUtility::canBeInterpretedAsInteger($newUid)) {
                $this->recordStateService->mirror($table, (int) $newUid, $fieldArray);
            }
        }

        if ($this->shouldRefreshPageTree($table, $fieldArray)) {
            BackendUtility::setUpdateSignal('updatePageTree');
        }

        $this->notifyContentChangeOnLiveSave($status, $table, $id, $fieldArray, $dataHandler);
    }

    /**
     * The page tree node color is derived from the content planner status field, but the core does
     * not treat this custom field as tree-relevant — so a FormEngine save would not refresh the tree.
     *
     * @param array<string, mixed> $fieldArray
     */
    public function shouldRefreshPageTree(string $table, array $fieldArray): bool
    {
        return 'pages' === $table && array_key_exists(Configuration::FIELD_STATUS, $fieldArray);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function clearCachePostProc(array $params): void
    {
        $rawTags = $params['tags'] ?? [];
        $tags = array_is_list($rawTags) ? $rawTags : array_keys($rawTags);
        $this->cache->flushByTags($tags);
    }

    /**
     * Publish-time trigger of the content-change notifications, called from {@see self::processCmdmap_postProcess()}.
     *
     * Content-change notifications (issue #309) are the one notification type in this extension
     * that deliberately fires on *publish*, not on save - see Documentation/DeveloperCorner/Notifications.rst
     * "Workspaces" for why every other type (status/assignee/comment) differs on purpose. A
     * workspace publish reaches DataHandler as a `cmd[table][liveUid]['version'] = ['action' =>
     * 'swap', ...]` command (see {@see \TYPO3\TestingFramework\Core\Functional\Framework\DataHandling\ActionService::publishRecords()}
     * for the exact shape); this hook fires for it regardless of which hook object actually
     * performed the swap, since DataHandler always runs every registered `processCmdmap_postProcess`
     * after handling a command, whether that command was handled by its own switch or fully
     * intercepted by another hook's `processCmdmap()` (e.g. EXT:workspaces).
     *
     * @throws Exception
     */
    private function notifyContentChangeOnPublish(string $command, string $table, string|int $id, mixed $value): void
    {
        if (!ExtensionUtility::isFeatureEnabled(Configuration::FEATURE_NOTIFICATION_CONTENT_CHANGED)) {
            return;
        }

        if ('version' !== $command || !is_array($value) || 'swap' !== ($value['action'] ?? null)) {
            return;
        }

        if (!MathUtility::canBeInterpretedAsInteger($id)) {
            return;
        }

        $this->contentChangeNotificationService->recordChange($table, (int) $id, $this->currentBackendUserUid());
    }

    /**
     * Fields that count as an actual content change.
     *
     * Two kinds of write reach this hook without an editor having changed any content:
     * the content planner's own status/assignee/comment bookkeeping, which already has
     * dedicated notifications and would otherwise produce a second one for the same action,
     * and pure housekeeping such as a drag in the page module, which only moves a record.
     *
     * @param array<string, mixed> $fieldArray
     *
     * @return array<string, mixed>
     */
    private function contentFieldsOf(array $fieldArray): array
    {
        $ignored = [
            Configuration::FIELD_STATUS,
            Configuration::FIELD_ASSIGNEE,
            Configuration::FIELD_COMMENTS,
            'sorting',
            'tstamp',
        ];

        return array_diff_key($fieldArray, array_flip($ignored));
    }

    /**
     * Live (non-workspace) save trigger for issue #309's content-change notifications. A save
     * into a workspace is deliberately *not* notified here - see {@see self::notifyContentChangeOnPublish()}
     * for the publish-time trigger that covers that case instead. A save that touches no
     * content field means there is nothing to notify about.
     *
     * Reads the acting user's workspace off `$GLOBALS['BE_USER']` rather than `$dataHandler->BE_USER`:
     * the latter is only populated once `DataHandler::start()` has run, which every other actor
     * lookup in this class already sidesteps the same way (see {@see self::checkCommentResolved()}).
     *
     * @param array<string, mixed> $fieldArray
     *
     * @throws Exception
     */
    private function notifyContentChangeOnLiveSave(string $status, string $table, string|int $id, array $fieldArray, DataHandler $dataHandler): void
    {
        if (!ExtensionUtility::isFeatureEnabled(Configuration::FEATURE_NOTIFICATION_CONTENT_CHANGED)) {
            return;
        }

        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];
        if (0 !== $backendUser->workspace || [] === $this->contentFieldsOf($fieldArray)) {
            return;
        }

        $recordUid = 'new' === $status ? ($dataHandler->substNEWwithIDs[$id] ?? null) : $id;
        if (null === $recordUid || !MathUtility::canBeInterpretedAsInteger($recordUid)) {
            return;
        }

        $this->contentChangeNotificationService->recordChange($table, (int) $recordUid, $this->currentBackendUserUid());
    }

    private function currentBackendUserUid(): ?int
    {
        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];
        $userUid = (int) ($backendUser->user['uid'] ?? 0);

        return $userUid > 0 ? $userUid : null;
    }

    /**
     * The core iterates over a copy of the datamap and only evaluates $incomingFieldArray, so
     * comment fields must be changed there. A new comment has a "NEW..." id and is checked first,
     * so a denied comment is dropped before anything else is derived from it. The origin and edit
     * guards go before the to-do count, so to-dos are only counted from content that is stored.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>|null null drops the comment
     */
    private function processCommentFields(array $fields, string|int $id, DataHandler $dataHandler): ?array
    {
        if ($this->denyNewComment($fields, $id, $dataHandler)) {
            return null;
        }

        $fields = $this->dropCommentOriginChanges($fields, $id);
        $fields = $this->checkCommentEdited($fields, $id);
        $fields = $this->updateCommentTodo($fields);
        $fields = $this->checkCommentResolved($fields);

        return $this->fixNewCommentEntry($fields, $id, $dataHandler);
    }

    /**
     * Logs the denial when the user may not create the comment.
     *
     * @param array<string, mixed> $fields
     */
    private function denyNewComment(array $fields, string|int $id, DataHandler $dataHandler): bool
    {
        if (MathUtility::canBeInterpretedAsInteger($id) || CommentCreationGuard::isAllowed($fields, $dataHandler->BE_USER)) {
            return false;
        }

        $dataHandler->log(
            Configuration::TABLE_COMMENT,
            0,
            SystemLogDatabaseAction::INSERT,
            null,
            SystemLogErrorClassification::USER_ERROR,
            'Attempt to create comment on "{table}:{uid}" without permission',
            null,
            ['table' => (string) ($fields['foreign_table'] ?? ''), 'uid' => (int) ($fields['foreign_uid'] ?? 0)],
        );

        return true;
    }

    /**
     * Update the denormalized comment count on the parent record.
     *
     * @param array<string, mixed> $fieldArray
     */
    private function updateCommentCountRelation(string $status, string|int $id, array $fieldArray, DataHandler $dataHandler): void
    {
        // Direct path: foreign_table/foreign_uid available in saved fields
        if (array_key_exists('foreign_table', $fieldArray) && array_key_exists('foreign_uid', $fieldArray)) {
            $this->recordRepository->updateCommentsRelationByRecord($fieldArray['foreign_table'], (int) $fieldArray['foreign_uid']);

            return;
        }

        // Fallback for new comments (e.g. replies): read saved record from DB
        if ('new' === $status) {
            $resolvedId = $dataHandler->substNEWwithIDs[$id] ?? null;
            if (null !== $resolvedId) {
                $this->updateCountFromSavedComment((int) $resolvedId);
            }

            return;
        }

        // Resolve/unresolve: update count from existing comment
        if (array_key_exists('resolved_date', $fieldArray) && MathUtility::canBeInterpretedAsInteger($id)) {
            $this->updateCountFromSavedComment((int) $id);
        }
    }

    private function updateCountFromSavedComment(int $commentUid): void
    {
        $comment = $this->commentRepository->findByUid($commentUid);
        if ($comment && isset($comment['foreign_table'], $comment['foreign_uid'])) {
            $this->recordRepository->updateCommentsRelationByRecord($comment['foreign_table'], (int) $comment['foreign_uid']);
        }
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function fixNewCommentEntry(array $fields, string|int $id, DataHandler $dataHandler): array
    {
        if (MathUtility::canBeInterpretedAsInteger($id)) {
            return $fields;
        }

        $backendUser = $dataHandler->BE_USER;

        // The comment form never submits an author (the field is passthrough), so the acting user is
        // the author there. Only admins, which includes the CLI user, may attribute a comment to
        // someone else: that is what PlannerUtility::addCommentsToRecord() relies on. An empty or
        // zero value is no attribution and must not leave the comment authorless. The user is the one
        // the DataHandler authorises the write for, which can differ from $GLOBALS['BE_USER'].
        if (!$backendUser->isAdmin() || 0 === (int) ($fields['author'] ?? 0)) {
            $fields['author'] = $backendUser->getUserId();
        }

        return $this->flattenNestedReply($fields);
    }

    /**
     * Flatten nested replies: if parent_uid points to a reply, redirect to the root comment.
     * A parent on another record would show the reply in a thread the author may not access, so
     * it is demoted to a root comment.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function flattenNestedReply(array $fields): array
    {
        $parentUid = (int) ($fields['parent_uid'] ?? 0);
        if ($parentUid <= 0) {
            return $fields;
        }

        $parentComment = $this->commentRepository->findByUid($parentUid);
        if (!$parentComment || !$this->belongsToSameRecord($parentComment, $fields)) {
            return [...$fields, 'parent_uid' => 0];
        }

        if ((int) ($parentComment['parent_uid'] ?? 0) > 0) {
            return [...$fields, 'parent_uid' => $parentComment['parent_uid']];
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $parentComment
     * @param array<string, mixed> $fields
     */
    private function belongsToSameRecord(array $parentComment, array $fields): bool
    {
        return ($parentComment['foreign_table'] ?? null) === ($fields['foreign_table'] ?? null)
            && (int) ($parentComment['foreign_uid'] ?? 0) === (int) ($fields['foreign_uid'] ?? 0);
    }

    /**
     * Dispatch PSR-14 events for comment creation and resolution.
     *
     * @param array<string, mixed> $fieldArray
     */
    private function dispatchCommentEvents(string $status, string|int $id, array $fieldArray, DataHandler $dataHandler): void
    {
        if ('new' === $status) {
            $this->dispatchCommentCreatedEvent($id, $fieldArray, $dataHandler);
        }

        if ('update' === $status) {
            $this->dispatchCommentResolvedEvent($id, $fieldArray);
        }
    }

    /**
     * @param array<string, mixed> $fieldArray
     */
    private function dispatchCommentCreatedEvent(string|int $id, array $fieldArray, DataHandler $dataHandler): void
    {
        $resolvedId = $dataHandler->substNEWwithIDs[$id] ?? null;
        if (null === $resolvedId || !isset($fieldArray['foreign_table'], $fieldArray['foreign_uid'])) {
            return;
        }

        $authorUid = (int) ($fieldArray['author'] ?? 0);
        if ($authorUid <= 0) {
            /** @var BackendUserAuthentication $backendUser */
            $backendUser = $GLOBALS['BE_USER'];
            $authorUid = (int) $backendUser->getUserId();
        }

        $this->eventDispatcher->dispatch(new CommentCreatedEvent(
            $fieldArray['foreign_table'],
            (int) $fieldArray['foreign_uid'],
            (int) $resolvedId,
            $authorUid,
        ));
    }

    /**
     * @param array<string, mixed> $fieldArray
     */
    private function dispatchCommentResolvedEvent(string|int $id, array $fieldArray): void
    {
        if (!array_key_exists('resolved_date', $fieldArray) || (int) $fieldArray['resolved_date'] <= 0 || !MathUtility::canBeInterpretedAsInteger($id)) {
            return;
        }

        $comment = $this->commentRepository->findByUid((int) $id);
        if (!$comment || !isset($comment['foreign_table'], $comment['foreign_uid'])) {
            return;
        }

        /** @var BackendUserAuthentication $resolvedBackendUser */
        $resolvedBackendUser = $GLOBALS['BE_USER'];
        $this->eventDispatcher->dispatch(new CommentResolvedEvent(
            $comment['foreign_table'],
            (int) $comment['foreign_uid'],
            (int) $id,
            (int) $resolvedBackendUser->getUserId(),
        ));
    }

    /**
     * Logs the denial when the user may not delete the comment.
     *
     * @param array<string, mixed> $comment
     */
    private function denyCommentDeletion(int $id, array $comment, DataHandler $dataHandler): bool
    {
        if (PermissionUtility::canDeleteComment($comment)) {
            return false;
        }

        $dataHandler->log(
            Configuration::TABLE_COMMENT,
            $id,
            SystemLogDatabaseAction::DELETE,
            null,
            SystemLogErrorClassification::USER_ERROR,
            'Attempt to delete comment "{table}:{uid}" without permission',
            null,
            ['table' => Configuration::TABLE_COMMENT, 'uid' => $id],
        );

        return true;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function updateCommentTodo(array $fields): array
    {
        $content = $fields['content'] ?? '';
        if ('' === $content) {
            return $fields;
        }

        $todos = $this->parseTodos($content);

        return [...$fields, 'todo_total' => $todos['total'], 'todo_resolved' => $todos['resolved']];
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function checkCommentResolved(array $fields): array
    {
        $hasResolvedDateChange = array_key_exists('resolved_date', $fields);
        $hasResolvedUserChange = array_key_exists('resolved_user', $fields);

        // Guard any changes to resolved_date or resolved_user
        if (!$hasResolvedDateChange && !$hasResolvedUserChange) {
            return $fields;
        }

        // Check if user can resolve/unresolve comments
        if (!PermissionUtility::canResolveComment()) {
            // Remove both fields - user has no permission to change resolve state
            unset($fields['resolved_date'], $fields['resolved_user']);

            return $fields;
        }

        // User has permission - determine if resolving or unresolving
        $isResolving = $hasResolvedDateChange && 0 !== (int) $fields['resolved_date'];

        if ($isResolving) {
            // Resolving: set server-side values (never trust client values)
            /** @var BackendUserAuthentication $resolvedBackendUser */
            $resolvedBackendUser = $GLOBALS['BE_USER'];

            return [...$fields, 'resolved_user' => $resolvedBackendUser->user['uid'], 'resolved_date' => $this->context->getPropertyFromAspect('date', 'timestamp')];
        }

        // Unresolving: clear both fields
        return [...$fields, 'resolved_user' => 0, 'resolved_date' => 0];
    }

    /**
     * Set on creation only, also for admins: a later change would bypass the reply flattening and
     * leave comment counts and reply threads on the old record.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function dropCommentOriginChanges(array $fields, string|int $id): array
    {
        if (!MathUtility::canBeInterpretedAsInteger($id)) {
            return $fields;
        }

        return array_diff_key($fields, array_flip(self::COMMENT_ORIGIN_FIELDS));
    }

    /**
     * The core writes foreign_uid and foreign_table of every comment listed in the inline field
     * straight to the database, past the comment hooks. Only comments that already belong to this
     * record and new ones (their origin is set by the inline relation itself) may stay in the list.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function dropForeignInlineComments(array $fields, string $table, string|int $id, DataHandler $dataHandler): array
    {
        // A core copy submits the uids of the freshly copied comments for the new record, which still
        // has a temporary id. Paste updates and history rollbacks set the same flag, but carry request
        // or history data for an existing record, so the flag alone must not skip the filter.
        $isCopiedRecord = $dataHandler->dontProcessTransformations && !MathUtility::canBeInterpretedAsInteger($id);
        if ($isCopiedRecord || !array_key_exists(Configuration::FIELD_COMMENTS, $fields)) {
            return $fields;
        }

        $items = is_string($fields[Configuration::FIELD_COMMENTS]) ? GeneralUtility::trimExplode(',', $fields[Configuration::FIELD_COMMENTS], true) : [];
        // Comments are not workspace aware and keep the live uid of their record
        $liveId = MathUtility::canBeInterpretedAsInteger($id) ? (BackendUtility::getLiveVersionIdOfRecord($table, (int) $id) ?? (int) $id) : null;
        $ownItems = array_filter($items, fn (string $item): bool => $this->isOwnOrNewComment($item, $table, $liveId));

        if ([] === $ownItems) {
            // An empty list would still reset the stored comment count of the record to zero
            unset($fields[Configuration::FIELD_COMMENTS]);

            return $fields;
        }

        return [...$fields, Configuration::FIELD_COMMENTS => implode(',', $ownItems)];
    }

    /**
     * @throws Exception
     */
    private function isOwnOrNewComment(string $item, string $table, ?int $liveId): bool
    {
        if (str_starts_with($item, 'NEW')) {
            return true;
        }

        $uid = str_starts_with($item, Configuration::TABLE_COMMENT.'_') ? substr($item, strlen(Configuration::TABLE_COMMENT) + 1) : $item;
        if (null === $liveId || !MathUtility::canBeInterpretedAsInteger($uid)) {
            return false;
        }

        $comment = $this->commentRepository->findByUid((int) $uid);

        return is_array($comment) && $comment['foreign_table'] === $table && (int) $comment['foreign_uid'] === $liveId;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function checkCommentEdited(array $fields, string|int $id): array
    {
        // Internal marker set by CommentEditorController::commentToggleTodoAction() (CP-30, #389), not a
        // TCA column, so the core ignores it on write. Ticking a to-do checkbox changes `content`
        // but is not a text edit, so it must not trip the "edited" flag.
        if (!MathUtility::canBeInterpretedAsInteger($id)
            || !array_key_exists('content', $fields)
            || true === ($fields['__todoToggle'] ?? false)
        ) {
            return $fields;
        }

        $originalRecord = $this->commentRepository->findByUid((int) $id);
        if (!$originalRecord || $originalRecord['content'] === $fields['content']) {
            return $fields;
        }

        if (!PermissionUtility::canEditComment($originalRecord)) {
            unset($fields['content']);

            return $fields;
        }

        return [...$fields, 'edited' => 1];
    }

    /**
     * @return array<string, int>
     */
    private function parseTodos(string $htmlContent): array
    {
        $dom = new DOMDocument();
        // Use libxml error handling instead of @ suppression
        $previousLibXmlUseErrors = libxml_use_internal_errors(true);
        $success = $dom->loadHTML($htmlContent);
        libxml_use_internal_errors($previousLibXmlUseErrors);

        $todos = ['total' => 0, 'resolved' => 0, 'pending' => 0];
        if (!$success) {
            return $todos;
        }

        foreach ($dom->getElementsByTagName('input') as $checkbox) {
            if ('checkbox' === $checkbox->getAttribute('type')) {
                ++$todos['total'];
                $checkbox->hasAttribute('checked') ? $todos['resolved']++ : $todos['pending']++;
            }
        }

        return $todos;
    }
}

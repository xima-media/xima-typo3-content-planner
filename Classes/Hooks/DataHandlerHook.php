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
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\SysLog\Action\Database as SystemLogDatabaseAction;
use TYPO3\CMS\Core\SysLog\Error as SystemLogErrorClassification;
use TYPO3\CMS\Core\Utility\MathUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{CommentRepository, RecordRepository};
use Xima\XimaTypo3ContentPlanner\Event\{CommentCreatedEvent, CommentResolvedEvent};
use Xima\XimaTypo3ContentPlanner\Manager\StatusChangeManager;
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

use function array_key_exists;

/**
 * DataHandlerHook.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final readonly class DataHandlerHook // @phpstan-ignore-line complexity.classLike
{
    public function __construct(
        private FrontendInterface $cache,
        private StatusChangeManager $statusChangeManager,
        private RecordRepository $recordRepository,
        private CommentRepository $commentRepository,
        private EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * Hook: processDatamap_preProcessFieldArray.
     *
     * @param array<string, mixed> $incomingFieldArray
     * @param string               $table
     * @param string|int           $id
     *
     * @throws Exception
     */
    public function processDatamap_preProcessFieldArray(array &$incomingFieldArray, $table, $id, DataHandler $dataHandler): void
    {
        // Only process comments while the comment record itself is being handled — the hook fires
        // once per datamap record, so guarding on the datamap alone re-ran this for every record.
        // Must run before the integer-id early return below: a newly created comment has a "NEW..."
        // id, which fixNewCommentEntry() specifically needs to resolve.
        if (Configuration::TABLE_COMMENT === $table) {
            $this->updateCommentTodo($dataHandler);
            $this->checkCommentResolved($dataHandler);
            $this->checkCommentEdited($dataHandler);
            $this->fixNewCommentEntry($dataHandler);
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
        if ('delete' !== $command || !MathUtility::canBeInterpretedAsInteger($id)) {
            return;
        }

        if (null !== BackendUtility::getRecord($table, (int) $id)) {
            return;
        }

        if (ExtensionUtility::isRegisteredRecordTable($table)) {
            $this->commentRepository->deleteAllCommentsByRecord((int) $id, $table);
        }

        if (Configuration::TABLE_STATUS === $table) {
            foreach (ExtensionUtility::getRecordTables() as $recordTable) {
                $this->statusChangeManager->clearStatusOfExtensionRecords($recordTable, (int) $id);
            }

            // Those are raw writes, so clearCachePostProc() never hears about them: the tags
            // the DataHandler reports describe the status record, while the cached listings
            // are tagged by the record tables just emptied. Deleting a status is a rare
            // administrative action, so flushing the extension's own cache wholesale is
            // cheaper than working out which rows were touched.
            $this->cache->flush();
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
        if (Configuration::TABLE_COMMENT === array_key_first($dataHandler->datamap)) {
            $this->updateCommentTodo($dataHandler);
            $this->checkCommentResolved($dataHandler);
            $this->checkCommentEdited($dataHandler);

            // Workaround to solve relation of comments created within the modal
            $this->fixNewCommentEntry($dataHandler);
        }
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

        if ($this->shouldRefreshPageTree($table, $fieldArray)) {
            BackendUtility::setUpdateSignal('updatePageTree');
        }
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
        if (array_key_exists('uid_page', $params) && array_key_exists('table', $params)) {
            $tags[] = $params['table'].'__pageId__'.$params['uid_page'];
        }
        $this->cache->flushByTags($tags);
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

    private function fixNewCommentEntry(DataHandler $dataHandler): void
    {
        $id = null;
        foreach (array_keys($dataHandler->datamap[Configuration::TABLE_COMMENT]) as $key) {
            if (!MathUtility::canBeInterpretedAsInteger($key)) {
                $id = $key;
            }
        }

        if (null === $id) {
            return;
        }
        // The comment form never submits an author (the field is passthrough), so the current user
        // is the author there. Programmatic writes like PlannerUtility::addCommentsToRecord() do
        // provide one, and that attribution must survive. An empty or zero value is no attribution
        // and must not leave the comment authorless.
        if (0 === (int) ($dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['author'] ?? 0)) {
            /** @var BackendUserAuthentication $backendUser */
            $backendUser = $GLOBALS['BE_USER'];
            $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['author'] = $backendUser->getUserId();
        }

        $this->flattenNestedReply($dataHandler, $id);

        if (array_key_exists(Configuration::TABLE_COMMENT, $dataHandler->defaultValues)) {
            // @ToDo: Why are default values doesn't seem to be set as expected?
            foreach ($dataHandler->defaultValues[Configuration::TABLE_COMMENT] as $key => $value) {
                $dataHandler->datamap[Configuration::TABLE_COMMENT][$id][$key] = $value;
            }
        }
    }

    /**
     * Flatten nested replies: if parent_uid points to a reply, redirect to the root comment.
     */
    private function flattenNestedReply(DataHandler $dataHandler, string $id): void
    {
        if (!isset($dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['parent_uid'])) {
            return;
        }

        $parentUid = (int) $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['parent_uid'];
        if ($parentUid <= 0) {
            return;
        }

        $parentComment = $this->commentRepository->findByUid($parentUid);
        if (!$parentComment) {
            // Parent deleted — demote to root comment
            $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['parent_uid'] = 0;

            return;
        }

        if ((int) ($parentComment['parent_uid'] ?? 0) > 0) {
            $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['parent_uid'] = $parentComment['parent_uid'];
        }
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

    private function updateCommentTodo(DataHandler $dataHandler): void
    {
        foreach (array_keys($dataHandler->datamap[Configuration::TABLE_COMMENT]) as $id) {
            if (!array_key_exists('content', $dataHandler->datamap[Configuration::TABLE_COMMENT][$id])) {
                continue;
            }

            $content = $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['content'];
            if ('' === $content) {
                continue;
            }

            $todos = $this->parseTodos($content);
            $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['todo_total'] = $todos['total'];
            $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['todo_resolved'] = $todos['resolved'];
        }
    }

    private function checkCommentResolved(DataHandler $dataHandler): void
    {
        foreach (array_keys($dataHandler->datamap[Configuration::TABLE_COMMENT]) as $id) {
            $commentData = $dataHandler->datamap[Configuration::TABLE_COMMENT][$id];
            $hasResolvedDateChange = array_key_exists('resolved_date', $commentData);
            $hasResolvedUserChange = array_key_exists('resolved_user', $commentData);

            // Guard any changes to resolved_date or resolved_user
            if (!$hasResolvedDateChange && !$hasResolvedUserChange) {
                continue;
            }

            // Check if user can resolve/unresolve comments
            if (!PermissionUtility::canResolveComment()) {
                // Remove both fields - user has no permission to change resolve state
                unset(
                    $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['resolved_date'],
                    $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['resolved_user'],
                );
                continue;
            }

            // User has permission - determine if resolving or unresolving
            $isResolving = $hasResolvedDateChange && 0 !== (int) $commentData['resolved_date'];

            if ($isResolving) {
                // Resolving: set server-side values (never trust client values)
                /** @var BackendUserAuthentication $resolvedBackendUser */
                $resolvedBackendUser = $GLOBALS['BE_USER'];
                $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['resolved_user'] = $resolvedBackendUser->user['uid'];
                $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['resolved_date'] = time();
            } else {
                // Unresolving: clear both fields
                $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['resolved_user'] = 0;
                $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['resolved_date'] = 0;
            }
        }
    }

    /**
     * @throws Exception
     */
    private function checkCommentEdited(DataHandler $dataHandler): void
    {
        foreach (array_keys($dataHandler->datamap[Configuration::TABLE_COMMENT]) as $id) {
            if (MathUtility::canBeInterpretedAsInteger($id)) {
                $this->checkSingleCommentEdited($dataHandler, $id);
            }
        }
    }

    /**
     * @throws Exception
     */
    private function checkSingleCommentEdited(DataHandler $dataHandler, string|int $id): void
    {
        $commentData = $dataHandler->datamap[Configuration::TABLE_COMMENT][$id];

        // Internal marker set by CommentTodoController::toggleTodoAction() (CP-30, #389) -
        // not a TCA column, never persisted. Ticking a to-do checkbox changes the `content`
        // string but isn't a text edit, so it must not trip the "edited" flag the way a real
        // content rewrite does. Left in place rather than unset: this hook runs twice per
        // save (processDatamap_beforeStart and _preProcessFieldArray), and only the first
        // pass would see an unset marker.
        if (!array_key_exists('content', $commentData) || true === ($commentData['__todoToggle'] ?? false)) {
            return;
        }

        $originalRecord = $this->commentRepository->findByUid((int) $id);
        if (!$originalRecord || $originalRecord['content'] === $commentData['content']) {
            return;
        }

        if (!PermissionUtility::canEditComment($originalRecord)) {
            unset($dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['content']);

            return;
        }

        $dataHandler->datamap[Configuration::TABLE_COMMENT][$id]['edited'] = 1;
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

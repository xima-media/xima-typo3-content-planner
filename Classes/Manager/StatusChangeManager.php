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

namespace Xima\XimaTypo3ContentPlanner\Manager;

use Doctrine\DBAL\Exception;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\EventDispatcher\EventDispatcher;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{CommentRepository, RecordRepository};
use Xima\XimaTypo3ContentPlanner\Event\{AssigneeChangedEvent, StatusChangeEvent};
use Xima\XimaTypo3ContentPlanner\Utility\Data\ContentUtility;
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

use function array_key_exists;
use function is_array;

/**
 * StatusChangeManager.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class StatusChangeManager
{
    /**
     * Side effects waiting for the core to write the record, keyed by "table:uid". They are
     * collected while the field array is shaped, before the core checks the permissions, and
     * run by applyStatusChangeSideEffects() once the write has happened.
     *
     * @var array<string, array{fieldArray: array<string, mixed>, preRecord: array<string, mixed>|false}>
     */
    private array $pendingSideEffects = [];

    public function __construct(
        private readonly EventDispatcher $eventDispatcher,
        private readonly RecordRepository $recordRepository,
        private readonly CommentRepository $commentRepository,
        private readonly ConnectionPool $connectionPool,
        private readonly ContentPlannerFieldAuthorizer $fieldAuthorizer,
    ) {}

    /**
     * Shapes the field array only. Comment deletion, AssigneeChangedEvent, StatusChangeEvent and
     * the cascading reset are deferred to applyStatusChangeSideEffects(), since the core has not
     * yet checked here whether the user may modify the record.
     *
     * Reassigning a record does not touch the status field (see UrlUtility::getAssignUri()), so
     * an assignee-only change has to pass through here as well: it is authorised, and it still
     * reaches the assignment watcher.
     *
     * @param array<string, mixed> $incomingFieldArray
     *
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    public function processContentPlannerFields(array $incomingFieldArray, string $table, int $id): array
    {
        unset($this->pendingSideEffects[$table.':'.$id]);

        $hasStatusChange = isset($incomingFieldArray[Configuration::FIELD_STATUS]);
        $hasAssigneeChange = array_key_exists(Configuration::FIELD_ASSIGNEE, $incomingFieldArray);

        if (!$hasStatusChange && !$hasAssigneeChange) {
            return $incomingFieldArray;
        }

        [$incomingFieldArray, $authorised] = $this->authoriseContentPlannerFields($incomingFieldArray, $table, $hasStatusChange);
        if (!$authorised) {
            return $incomingFieldArray;
        }

        // Hidden and expired records are read too: a status is tracked on them regardless, and
        // their current assignee decides whether an unassignment is allowed.
        $preRecord = $this->recordRepository->findByUid($table, $id, true);
        $preRecord = is_array($preRecord) ? $preRecord : false;

        $incomingFieldArray = $this->applyContentPlannerChanges($incomingFieldArray, $preRecord, $hasStatusChange);
        $this->pendingSideEffects[$table.':'.$id] = ['fieldArray' => $incomingFieldArray, 'preRecord' => $preRecord];

        return $incomingFieldArray;
    }

    /**
     * Runs the side effects collected by processContentPlannerFields(). Only call this once the
     * core has written the record, so a write it rejected leaves comments and listeners untouched.
     * $writtenFields is the field array the core stored: it only holds changed fields, so a status
     * or assignee that was unchanged or dropped by the core triggers nothing.
     *
     * @param array<string, mixed> $writtenFields
     *
     * @throws Exception
     */
    public function applyStatusChangeSideEffects(string $table, int $id, array $writtenFields): void
    {
        $pending = $this->pendingSideEffects[$table.':'.$id] ?? null;
        unset($this->pendingSideEffects[$table.':'.$id]);

        if (null === $pending) {
            return;
        }

        $statusWritten = array_key_exists(Configuration::FIELD_STATUS, $writtenFields) && array_key_exists(Configuration::FIELD_STATUS, $pending['fieldArray']);

        if ($statusWritten && null === $pending['fieldArray'][Configuration::FIELD_STATUS] && ExtensionUtility::isFeatureEnabled(Configuration::FEATURE_CLEAR_COMMENTS_ON_STATUS_RESET)) {
            $this->commentRepository->deleteAllCommentsByRecord($id, $table);
        }

        if (array_key_exists(Configuration::FIELD_ASSIGNEE, $writtenFields)) {
            $this->handleAssigneeChange($pending['fieldArray'], $pending['preRecord'], $table, $id);
        }

        if ($statusWritten) {
            $this->handleStatusChange($pending['fieldArray'], $pending['preRecord'], $table, $id);
        }
    }

    /**
     * Mass-clear cascade (e.g. clearing all content elements under a page on page-status-reset,
     * or clearing every record referencing a deleted status). Deliberately dispatches no events
     * and creates no watcher relations: this is an administrative cascade over an arbitrary
     * number of records with no single meaningful "actor" or "previous/new status" pair per row,
     * so emitting one StatusChangeEvent per affected record would be both misleading and a
     * potential event storm. See Documentation/DeveloperCorner/Events.rst.
     */
    public function clearStatusOfExtensionRecords(string $table, ?int $status = null, ?int $pid = null): void
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder
            ->update($table)
            ->set(Configuration::FIELD_STATUS, null)
        ;

        if ((bool) $status) {
            $queryBuilder->andWhere(
                $queryBuilder->expr()->eq(Configuration::FIELD_STATUS, $status),
            );
        }

        if ((bool) $pid) {
            $queryBuilder->andWhere(
                $queryBuilder->expr()->eq('pid', $pid),
            );
        }

        $queryBuilder->executeStatement();
    }

    /**
     * Normalises the incoming values and strips whatever the current user may not write.
     *
     * @param array<string, mixed> $incomingFieldArray
     *
     * @return array{0: array<string, mixed>, 1: bool} the (possibly modified) field array and whether anything may be written at all
     */
    private function authoriseContentPlannerFields(array $incomingFieldArray, string $table, bool $hasStatusChange): array
    {
        $incomingFieldArray = $this->nullableField($incomingFieldArray, Configuration::FIELD_ASSIGNEE);
        if ($hasStatusChange) {
            $incomingFieldArray = $this->nullableField($incomingFieldArray, Configuration::FIELD_STATUS);
        }

        if (!PermissionUtility::isTableAllowedForUser($table)) {
            unset($incomingFieldArray[Configuration::FIELD_STATUS], $incomingFieldArray[Configuration::FIELD_ASSIGNEE]);

            return [$incomingFieldArray, false];
        }

        if (!$hasStatusChange) {
            return [$incomingFieldArray, true];
        }

        [$incomingFieldArray, $allowed] = $this->fieldAuthorizer->assertStatus($incomingFieldArray);

        return [$incomingFieldArray, $allowed];
    }

    /**
     * @param array<string, mixed>       $incomingFieldArray
     * @param array<string, mixed>|false $preRecord
     *
     * @return array<string, mixed>
     */
    private function applyContentPlannerChanges(array $incomingFieldArray, array|false $preRecord, bool $hasStatusChange): array
    {
        // Only an assignee that came with the request is checked. What the status logic derives
        // below (the reset clears it, auto-assignment sets the current user) needs no assignment permission.
        [$incomingFieldArray] = $this->fieldAuthorizer->assertAssignee($incomingFieldArray, is_array($preRecord) ? $preRecord : []);

        if (!$hasStatusChange) {
            return $incomingFieldArray;
        }

        $incomingFieldArray = $this->handleStatusReset($incomingFieldArray);

        return is_array($preRecord) ? $this->handleAutoAssignment($incomingFieldArray, $preRecord) : $incomingFieldArray;
    }

    /**
     * @param array<string, mixed> $incomingFieldArray
     *
     * @return array<string, mixed>
     */
    private function handleStatusReset(array $incomingFieldArray): array
    {
        if (array_key_exists(Configuration::FIELD_STATUS, $incomingFieldArray) && null === $incomingFieldArray[Configuration::FIELD_STATUS]) {
            $incomingFieldArray[Configuration::FIELD_ASSIGNEE] = null;
        }

        return $incomingFieldArray;
    }

    /**
     * @param array<string, mixed> $incomingFieldArray
     * @param array<string, mixed> $preRecord
     *
     * @return array<string, mixed>
     */
    private function handleAutoAssignment(array $incomingFieldArray, array $preRecord): array
    {
        if (!ExtensionUtility::isFeatureEnabled(Configuration::FEATURE_AUTO_ASSIGN)) {
            return $incomingFieldArray;
        }

        if (null === $incomingFieldArray[Configuration::FIELD_STATUS]) {
            return $incomingFieldArray;
        }

        if (array_key_exists(Configuration::FIELD_ASSIGNEE, $incomingFieldArray)
            && null !== $incomingFieldArray[Configuration::FIELD_ASSIGNEE]) {
            return $incomingFieldArray;
        }

        $hadNoStatusBefore = null === $preRecord[Configuration::FIELD_STATUS]
            || 0 === $preRecord[Configuration::FIELD_STATUS];

        if ($hadNoStatusBefore) {
            /** @var BackendUserAuthentication $backendUser */
            $backendUser = $GLOBALS['BE_USER'];
            $incomingFieldArray[Configuration::FIELD_ASSIGNEE] = $backendUser->getUserId();
        }

        return $incomingFieldArray;
    }

    /**
     * @param array<string, mixed>       $incomingFieldArray
     * @param array<string, mixed>|false $preRecord
     */
    private function handleAssigneeChange(array $incomingFieldArray, array|false $preRecord, string $table, int $id): void
    {
        if (!is_array($preRecord) || !array_key_exists(Configuration::FIELD_ASSIGNEE, $incomingFieldArray)) {
            return;
        }

        $previousAssignee = $this->positiveUid($preRecord[Configuration::FIELD_ASSIGNEE] ?? null);
        $newAssignee = null !== $incomingFieldArray[Configuration::FIELD_ASSIGNEE] ? (int) $incomingFieldArray[Configuration::FIELD_ASSIGNEE] : null;

        if ($previousAssignee === $newAssignee) {
            return;
        }

        $this->eventDispatcher->dispatch(new AssigneeChangedEvent($table, $id, $previousAssignee, $newAssignee, PermissionUtility::getCurrentUserId()));
    }

    /**
     * @param array<string, mixed>       $incomingFieldArray
     * @param array<string, mixed>|false $preRecord
     *
     * @throws Exception
     */
    private function handleStatusChange(array $incomingFieldArray, array|false $preRecord, string $table, int $id): void
    {
        if (!is_array($preRecord) || !$this->isStatusFieldChanged($incomingFieldArray, $preRecord)) {
            return;
        }

        $previousStatus = ContentUtility::getStatus($this->positiveUid($preRecord[Configuration::FIELD_STATUS] ?? null));
        $newStatus = ContentUtility::getStatus($this->positiveUid($incomingFieldArray[Configuration::FIELD_STATUS] ?? null));
        $this->eventDispatcher->dispatch(new StatusChangeEvent($table, $id, $incomingFieldArray, $previousStatus, $newStatus, PermissionUtility::getCurrentUserId()));

        if (null === $incomingFieldArray[Configuration::FIELD_STATUS] && ExtensionUtility::isFeatureEnabled(Configuration::FEATURE_RESET_CONTENT_ELEMENT_STATUS_ON_PAGE_RESET)) {
            $this->clearStatusOfExtensionRecords('tt_content', null, $id);
        }
    }

    private function positiveUid(mixed $value): ?int
    {
        return is_numeric($value) && $value > 0 ? (int) $value : null;
    }

    /**
     * @param array<string, mixed> $incomingFieldArray
     *
     * @return array<string, mixed>
     */
    private function nullableField(array $incomingFieldArray, string $field): array
    {
        if (array_key_exists($field, $incomingFieldArray) && ('' === $incomingFieldArray[$field] || 0 === $incomingFieldArray[$field])) {
            $incomingFieldArray[$field] = null;
        }

        return $incomingFieldArray;
    }

    /**
     * @param array<string, mixed> $incomingFieldArray
     * @param array<string, mixed> $preRecord
     */
    private function isStatusFieldChanged(array $incomingFieldArray, array $preRecord): bool
    {
        return $preRecord[Configuration::FIELD_STATUS] !== $incomingFieldArray[Configuration::FIELD_STATUS];
    }
}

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
use Xima\XimaTypo3ContentPlanner\Event\StatusChangeEvent;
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
    ) {}

    /**
     * Shapes the field array only. Comment deletion, StatusChangeEvent and the cascading reset
     * are deferred to applyStatusChangeSideEffects(), since the core has not yet checked here
     * whether the user may modify the record.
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

        if (!isset($incomingFieldArray[Configuration::FIELD_STATUS])) {
            return array_key_exists(Configuration::FIELD_ASSIGNEE, $incomingFieldArray)
                ? $this->enforceAssigneePermission($incomingFieldArray, $table, $id)
                : $incomingFieldArray;
        }

        $incomingFieldArray = $this->nullableField($incomingFieldArray, Configuration::FIELD_ASSIGNEE);
        $incomingFieldArray = $this->nullableField($incomingFieldArray, Configuration::FIELD_STATUS);

        $newStatusUid = $incomingFieldArray[Configuration::FIELD_STATUS];
        if (!PermissionUtility::isTableAllowedForUser($table) || !$this->isStatusChangeAllowed($newStatusUid)) {
            unset($incomingFieldArray[Configuration::FIELD_STATUS], $incomingFieldArray[Configuration::FIELD_ASSIGNEE]);

            return $incomingFieldArray;
        }

        if (null !== $newStatusUid && array_key_exists(Configuration::FIELD_ASSIGNEE, $incomingFieldArray)) {
            $incomingFieldArray = $this->enforceAssigneePermission($incomingFieldArray, $table, $id);
        }

        $incomingFieldArray = $this->handleStatusReset($incomingFieldArray);

        $preRecord = $this->recordRepository->findByUid($table, $id);
        if (is_array($preRecord)) {
            $incomingFieldArray = $this->handleAutoAssignment($incomingFieldArray, $preRecord);
        }

        $this->pendingSideEffects[$table.':'.$id] = ['fieldArray' => $incomingFieldArray, 'preRecord' => $preRecord];

        return $incomingFieldArray;
    }

    /**
     * Runs the side effects collected by processContentPlannerFields(). Only call this once the
     * core has written the record, so a write it rejected leaves comments and listeners untouched.
     * $writtenFields is the field array the core stored: it only holds changed fields, so a status
     * that was unchanged or dropped by the core triggers nothing.
     *
     * @param array<string, mixed> $writtenFields
     *
     * @throws Exception
     */
    public function applyStatusChangeSideEffects(string $table, int $id, array $writtenFields): void
    {
        $pending = $this->pendingSideEffects[$table.':'.$id] ?? null;
        unset($this->pendingSideEffects[$table.':'.$id]);

        if (null === $pending || !array_key_exists(Configuration::FIELD_STATUS, $writtenFields)) {
            return;
        }

        if (null === $pending['fieldArray'][Configuration::FIELD_STATUS] && ExtensionUtility::isFeatureEnabled(Configuration::FEATURE_CLEAR_COMMENTS_ON_STATUS_RESET)) {
            $this->commentRepository->deleteAllCommentsByRecord($id, $table);
        }

        $this->handleStatusChange($pending['fieldArray'], $pending['preRecord'], $table, $id);
    }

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

    private function isStatusChangeAllowed(mixed $newStatusUid): bool
    {
        return null === $newStatusUid
            ? PermissionUtility::canUnsetStatus()
            : PermissionUtility::canChangeStatus((int) $newStatusUid);
    }

    /**
     * Drops the assignee change unless the user may assign themselves (assign-self) or anyone (assign-others).
     * Unassigning is checked against the current assignee.
     *
     * @param array<string, mixed> $incomingFieldArray
     *
     * @return array<string, mixed>
     */
    private function enforceAssigneePermission(array $incomingFieldArray, string $table, int $id): array
    {
        $incomingFieldArray = $this->nullableField($incomingFieldArray, Configuration::FIELD_ASSIGNEE);

        if (!PermissionUtility::isTableAllowedForUser($table) || !$this->isAssigneeChangeAllowed($incomingFieldArray[Configuration::FIELD_ASSIGNEE], $table, $id)) {
            unset($incomingFieldArray[Configuration::FIELD_ASSIGNEE]);
        }

        return $incomingFieldArray;
    }

    private function isAssigneeChangeAllowed(mixed $newAssignee, string $table, int $id): bool
    {
        $affectedUserId = (int) $newAssignee;
        if (0 === $affectedUserId) {
            $preRecord = $this->recordRepository->findByUid($table, $id, true);
            $affectedUserId = is_array($preRecord) ? (int) ($preRecord[Configuration::FIELD_ASSIGNEE] ?? 0) : 0;
        }

        if (0 === $affectedUserId) {
            return true;
        }

        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];

        return $affectedUserId === (int) $backendUser->getUserId()
            ? PermissionUtility::canAssignSelf()
            : PermissionUtility::canAssignOthers();
    }

    /**
     * @param array<string, mixed> $incomingFieldArray
     *
     * @return array<string, mixed>
     */
    private function handleStatusReset(array $incomingFieldArray): array
    {
        if (null === $incomingFieldArray[Configuration::FIELD_STATUS]) {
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
     *
     * @throws Exception
     */
    private function handleStatusChange(array $incomingFieldArray, array|false $preRecord, string $table, int $id): void
    {
        if (!is_array($preRecord) || !$this->isStatusFieldChanged($incomingFieldArray, $preRecord)) {
            return;
        }

        $previousStatus = isset($preRecord[Configuration::FIELD_STATUS]) && is_numeric($preRecord[Configuration::FIELD_STATUS]) && $preRecord[Configuration::FIELD_STATUS] > 0 ? ContentUtility::getStatus((int) $preRecord[Configuration::FIELD_STATUS]) : null;
        $newStatus = isset($incomingFieldArray[Configuration::FIELD_STATUS]) && is_numeric($incomingFieldArray[Configuration::FIELD_STATUS]) && $incomingFieldArray[Configuration::FIELD_STATUS] > 0 ? ContentUtility::getStatus((int) $incomingFieldArray[Configuration::FIELD_STATUS]) : null;
        $this->eventDispatcher->dispatch(new StatusChangeEvent($table, $id, $incomingFieldArray, $previousStatus, $newStatus));

        if (null === $incomingFieldArray[Configuration::FIELD_STATUS] && ExtensionUtility::isFeatureEnabled(Configuration::FEATURE_RESET_CONTENT_ELEMENT_STATUS_ON_PAGE_RESET)) {
            $this->clearStatusOfExtensionRecords('tt_content', null, $id);
        }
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

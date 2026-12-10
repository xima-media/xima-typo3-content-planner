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

namespace Xima\XimaTypo3ContentPlanner\Service;

use Doctrine\DBAL\Exception;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\{Connection, ConnectionPool};
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\RecordState;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{RecordRepository, RecordStateRepository};
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

use function array_map;
use function intval;
use function is_int;
use function is_numeric;

/**
 * RecordStateService.
 *
 * Single writer of status and assignee of a record, into the record state table. Dispatches no
 * events and checks no permissions: the callers are the silent writers (CLI, API) and
 * {@see RecordStateChanger}, which did both before the write.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class RecordStateService
{
    public function __construct(
        private readonly RecordStateRepository $stateRepository,
        private readonly RecordRepository $recordRepository,
        private readonly Context $context,
        private readonly ConnectionPool $connectionPool,
    ) {}

    /**
     * Writes without events and without watcher relations: callers are the CLI and third-party
     * integrations, which can touch many records per call without a reliable actor, so one
     * event per record would risk an event storm (see Documentation/DeveloperCorner/Events.rst).
     *
     * The "changed" and "assigned" stamps only move when the value really differs from the stored
     * row. Tables that are not registered record tables and records that do not exist are left alone.
     *
     * @param int|bool|null $assignee false leaves the assignee unchanged, null clears it
     *
     * @throws Exception
     */
    public function write(string $table, int $uid, ?int $status, int|bool|null $assignee = false): void
    {
        if (!ExtensionUtility::isRegisteredRecordTable($table)) {
            return;
        }

        if ([] === $this->recordRepository->existingUids($table, [$uid])) {
            $this->forget($table, $uid);

            return;
        }

        $current = $this->stateRepository->find($table, $uid) ?? new RecordState($table, $uid);
        $newStatus = $this->positiveUid($status);
        $newAssignee = is_int($assignee) || null === $assignee ? $this->positiveUid($assignee) : $current->assignee;
        $now = $this->now();
        $by = PermissionUtility::getCurrentUserId() ?? 0;

        [$changedAt, $changedBy] = $this->stamp($current->status, $newStatus, $current->changedAt, $current->changedBy, $now, $by);
        [$assignedAt, $assignedBy] = $this->stamp($current->assignee, $newAssignee, $current->assignedAt, $current->assignedBy, $now, $by);

        $this->stateRepository->save(new RecordState($table, $uid, $newStatus, $newAssignee, $changedAt, $changedBy, $assignedAt, $assignedBy));
    }

    /**
     * Clears the status of many records at once, the assignee stays. Dispatches no events:
     * a cascade has no single actor or previous status per record.
     *
     * @throws Exception
     */
    public function clearStatus(string $table, ?int $status = null, ?int $pid = null): void
    {
        $now = $this->now();

        foreach ($this->stateRepository->findMany($table, $this->uidsWithStatus($table, $status, $pid)) as $state) {
            $this->stateRepository->save($state->withoutStatus($now));
        }
    }

    /**
     * @throws Exception
     */
    public function forget(string $table, int $uid): void
    {
        $this->stateRepository->delete($table, $uid);
    }

    /**
     * @return array{int, int} the stored stamp while the value is unchanged, otherwise now and the actor
     */
    private function stamp(?int $old, ?int $new, int $at, int $by, int $now, int $actor): array
    {
        return $old === $new ? [$at, $by] : [$now, $actor];
    }

    /**
     * UIDs of the records whose status is set, also of hidden, scheduled and soft-deleted ones:
     * a record keeps its status like any other, so the cascade must reach it as well.
     *
     * @return list<int>
     *
     * @throws Exception
     */
    private function uidsWithStatus(string $table, ?int $status, ?int $pid): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(Configuration::TABLE_RECORD_STATE);
        $queryBuilder->getRestrictions()->removeAll();
        $queryBuilder
            ->select('s.record_uid')
            ->from(Configuration::TABLE_RECORD_STATE, 's')
            ->where(
                $queryBuilder->expr()->eq('s.tablename', $queryBuilder->createNamedParameter($table)),
                $queryBuilder->expr()->isNotNull('s.status'),
            );
        if ((bool) $status) {
            $queryBuilder->andWhere($queryBuilder->expr()->eq('s.status', $queryBuilder->createNamedParameter($status, Connection::PARAM_INT)));
        }
        if ((bool) $pid) {
            $queryBuilder
                ->innerJoin('s', $table, 't', $queryBuilder->expr()->eq('t.uid', $queryBuilder->quoteIdentifier('s.record_uid')))
                ->andWhere($queryBuilder->expr()->eq('t.pid', $queryBuilder->createNamedParameter($pid, Connection::PARAM_INT)));
        }

        return array_map(intval(...), $queryBuilder->executeQuery()->fetchFirstColumn());
    }

    private function positiveUid(mixed $value): ?int
    {
        return is_numeric($value) && $value > 0 ? (int) $value : null;
    }

    private function now(): int
    {
        return (int) $this->context->getPropertyFromAspect('date', 'timestamp');
    }
}

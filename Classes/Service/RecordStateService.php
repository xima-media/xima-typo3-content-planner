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
use TYPO3\CMS\Core\Database\Query\Restriction\{EndTimeRestriction, HiddenRestriction, StartTimeRestriction};
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\RecordState;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{RecordRepository, RecordStateRepository};
use Xima\XimaTypo3ContentPlanner\Utility\Data\RecordRestrictionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

use function array_key_exists;
use function array_map;
use function intval;
use function is_numeric;

/**
 * RecordStateService.
 *
 * Single place that keeps the record state table and the legacy status and assignee columns
 * in step, until the columns are removed. Dispatches no events and checks no permissions:
 * the callers are the silent writers (CLI, API) and the DataHandler hooks, which did both
 * before the write.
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
     * @param int|bool|null $assignee false leaves the assignee unchanged, null clears it
     *
     * @throws Exception
     */
    public function write(string $table, int $uid, ?int $status, int|bool|null $assignee = false): void
    {
        $this->recordRepository->updateStatusByUid($table, $uid, $status, $assignee);
        $this->sync($table, $uid);
    }

    /**
     * Takes over what the DataHandler has just written to the legacy columns.
     *
     * @param array<string, mixed> $writtenFields fields the core stored, only these trigger a sync
     *
     * @throws Exception
     */
    public function mirror(string $table, int $liveUid, array $writtenFields): void
    {
        if (!array_key_exists(Configuration::FIELD_STATUS, $writtenFields) && !array_key_exists(Configuration::FIELD_ASSIGNEE, $writtenFields)) {
            return;
        }

        $this->sync($table, $liveUid);
    }

    /**
     * Clears the status of many records at once, the assignee stays. Dispatches no events:
     * a cascade has no single actor or previous status per record.
     *
     * @throws Exception
     */
    public function clearStatus(string $table, ?int $status = null, ?int $pid = null): void
    {
        $uids = $this->clearStatusColumn($table, $status, $pid);
        $states = $this->stateRepository->findMany($table, $uids);
        $now = $this->now();

        foreach ($states as $state) {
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
     * Copies status and assignee of the record into its state row. The "changed" and "assigned"
     * stamps only move when the value really differs from the stored row. Tables that are not
     * registered record tables are left alone, the record lookup could not find their rows.
     *
     * @throws Exception
     */
    public function sync(string $table, int $uid): void
    {
        if (!ExtensionUtility::isRegisteredRecordTable($table)) {
            return;
        }

        $legacy = $this->legacyState($table, $uid);
        if (null === $legacy) {
            $this->forget($table, $uid);

            return;
        }

        $status = $this->positiveUid($legacy['status']);
        $assignee = $this->positiveUid($legacy['assignee']);
        $current = $this->stateRepository->find($table, $uid) ?? new RecordState($table, $uid);
        $now = $this->now();
        $by = PermissionUtility::getCurrentUserId() ?? 0;

        [$changedAt, $changedBy] = $this->stamp($current->status, $status, $current->changedAt, $current->changedBy, $now, $by);
        [$assignedAt, $assignedBy] = $this->stamp($current->assignee, $assignee, $current->assignedAt, $current->assignedBy, $now, $by);

        $this->stateRepository->save(new RecordState($table, $uid, $status, $assignee, $changedAt, $changedBy, $assignedAt, $assignedBy));
    }

    /**
     * Status and assignee as the legacy columns hold them, null when the live record does not
     * exist. Hidden and scheduled records count, like for every status.
     *
     * @return array{status: int, assignee: int}|null
     *
     * @throws Exception
     */
    private function legacyState(string $table, int $uid): ?array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeByType(HiddenRestriction::class);
        $queryBuilder->getRestrictions()->removeByType(StartTimeRestriction::class);
        $queryBuilder->getRestrictions()->removeByType(EndTimeRestriction::class);
        $queryBuilder
            ->select(Configuration::FIELD_STATUS, Configuration::FIELD_ASSIGNEE)
            ->from($table)
            ->andWhere($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)));
        RecordRestrictionUtility::applyLiveRestrictions($queryBuilder, $table);

        $row = $queryBuilder->executeQuery()->fetchAssociative();

        return false === $row ? null : [
            'status' => (int) $row[Configuration::FIELD_STATUS],
            'assignee' => (int) $row[Configuration::FIELD_ASSIGNEE],
        ];
    }

    /**
     * @return array{int, int} the stored stamp while the value is unchanged, otherwise now and the actor
     */
    private function stamp(?int $old, ?int $new, int $at, int $by, int $now, int $actor): array
    {
        return $old === $new ? [$at, $by] : [$now, $actor];
    }

    /**
     * @return list<int> UIDs of the records whose status was set before
     *
     * @throws Exception
     */
    private function clearStatusColumn(string $table, ?int $status, ?int $pid): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        // A hidden, scheduled or soft-deleted record keeps its status like any other, so the
        // cascade must reach it as well.
        $queryBuilder->getRestrictions()->removeAll();
        $queryBuilder->select('uid')->from($table)->where($queryBuilder->expr()->isNotNull(Configuration::FIELD_STATUS));
        if ((bool) $status) {
            $queryBuilder->andWhere($queryBuilder->expr()->eq(Configuration::FIELD_STATUS, $queryBuilder->createNamedParameter($status, Connection::PARAM_INT)));
        }
        if ((bool) $pid) {
            $queryBuilder->andWhere($queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, Connection::PARAM_INT)));
        }
        $uids = array_map(intval(...), $queryBuilder->executeQuery()->fetchFirstColumn());
        if ([] === $uids) {
            return [];
        }

        $update = $this->connectionPool->getQueryBuilderForTable($table);
        $update
            ->update($table)
            ->set(Configuration::FIELD_STATUS, null)
            ->where($update->expr()->in('uid', $update->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)))
            ->executeStatement();

        return $uids;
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

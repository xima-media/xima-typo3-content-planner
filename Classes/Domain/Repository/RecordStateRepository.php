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

namespace Xima\XimaTypo3ContentPlanner\Domain\Repository;

use Doctrine\DBAL\{ArrayParameterType, Exception};
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\{Connection, ConnectionPool};
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\RecordState;

/**
 * RecordStateRepository.
 *
 * Single writer of the record state table: one row per planned record, keyed by table and
 * live UID. A state without status and assignee is never stored.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class RecordStateRepository
{
    private const TABLE = Configuration::TABLE_RECORD_STATE;

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly Context $context,
    ) {}

    /**
     * @throws Exception
     */
    public function find(string $table, int $uid): ?RecordState
    {
        return $this->findMany($table, [$uid])[$uid] ?? null;
    }

    /**
     * @param list<int> $uids
     *
     * @return array<int, RecordState> keyed by record UID, records without a row are absent
     *
     * @throws Exception
     */
    public function findMany(string $table, array $uids): array
    {
        if ([] === $uids) {
            return [];
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $rows = $queryBuilder
            ->select('*')
            ->from(self::TABLE)
            ->where(
                $queryBuilder->expr()->eq('tablename', $queryBuilder->createNamedParameter($table)),
                $queryBuilder->expr()->in('record_uid', $queryBuilder->createNamedParameter($uids, ArrayParameterType::INTEGER)),
            )
            ->executeQuery()
            ->fetchAllAssociative();

        $result = [];
        foreach ($rows as $row) {
            $state = RecordState::fromRow($row);
            $result[$state->uid] = $state;
        }

        return $result;
    }

    /**
     * Sub-select of the record uids of $table that have $column set, or one of $values.
     * The parameters are created on the outer builder, which executes the statement.
     *
     * @param 'status'|'assignee' $column
     * @param list<int>|null      $values
     */
    public function uidsSubSelect(QueryBuilder $outer, string $table, string $column = 'status', ?array $values = null): string
    {
        $subQuery = $this->connectionPool->getQueryBuilderForTable(self::TABLE);

        return $subQuery
            ->select('record_uid')
            ->from(self::TABLE)
            ->where(
                $subQuery->expr()->eq('tablename', $outer->createNamedParameter($table)),
                null === $values
                    ? $subQuery->expr()->gt($column, $outer->createNamedParameter(0, Connection::PARAM_INT))
                    : $subQuery->expr()->in($column, $outer->createNamedParameter($values, ArrayParameterType::INTEGER)),
            )
            ->getSQL();
    }

    /**
     * Sets status and assignee on rows of $table under the legacy column names. The state wins over the legacy columns, so the readers
     * of these rows do not care where the state lives.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     *
     * @throws Exception
     */
    public function mergeInto(string $table, array $rows): array
    {
        $states = $this->findMany($table, array_map(static fn (array $row): int => (int) $row['uid'], $rows));

        return array_map(static function (array $row) use ($states): array {
            $state = $states[(int) $row['uid']] ?? null;

            return array_merge($row, [
                Configuration::FIELD_STATUS => null === $state ? 0 : (int) $state->status,
                Configuration::FIELD_ASSIGNEE => null === $state ? 0 : (int) $state->assignee,
            ]);
        }, $rows);
    }

    /**
     * Like mergeInto() for one row, passing a missing row (false) through.
     *
     * @param array<string, mixed>|false $row
     *
     * @return array<string, mixed>|false
     *
     * @throws Exception
     */
    public function mergeIntoRow(string $table, array|false $row): array|false
    {
        return false === $row ? false : $this->mergeInto($table, [$row])[0];
    }

    /**
     * Store the state, or drop the row when the state is empty.
     *
     * UPDATE first, INSERT when nothing matched, and a second UPDATE when a concurrent
     * request inserted the row in between (the unique key rejects the duplicate insert).
     * MySQL reports changed rows, so saving an unchanged state in the same second also takes
     * that path. The end state is the same.
     *
     * @throws Exception
     */
    public function save(RecordState $state): void
    {
        if ($state->isEmpty()) {
            $this->delete($state->table, $state->uid);

            return;
        }

        if ($this->update($state) > 0) {
            return;
        }

        try {
            $this->insert($state);
        } catch (UniqueConstraintViolationException) {
            $this->update($state);
        }
    }

    /**
     * @throws Exception
     */
    public function delete(string $table, int $uid): void
    {
        $this->deleteMany($table, [$uid]);
    }

    /**
     * @param list<int> $uids
     *
     * @throws Exception
     */
    public function deleteMany(string $table, array $uids): void
    {
        if ([] === $uids) {
            return;
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder
            ->delete(self::TABLE)
            ->where(
                $queryBuilder->expr()->eq('tablename', $queryBuilder->createNamedParameter($table)),
                $queryBuilder->expr()->in('record_uid', $queryBuilder->createNamedParameter($uids, ArrayParameterType::INTEGER)),
            )
            ->executeStatement();
    }

    /**
     * @throws Exception
     */
    private function update(RecordState $state): int
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder->update(self::TABLE)->set('tstamp', $this->now());
        foreach ($this->values($state) as $field => $value) {
            $queryBuilder->set($field, $value);
        }

        return $queryBuilder
            ->where(
                $queryBuilder->expr()->eq('tablename', $queryBuilder->createNamedParameter($state->table)),
                $queryBuilder->expr()->eq('record_uid', $queryBuilder->createNamedParameter($state->uid, Connection::PARAM_INT)),
            )
            ->executeStatement();
    }

    /**
     * @throws Exception
     */
    private function insert(RecordState $state): void
    {
        $this->connectionPool->getConnectionForTable(self::TABLE)->insert(self::TABLE, [
            'tablename' => $state->table,
            'record_uid' => $state->uid,
            'crdate' => $this->now(),
            'tstamp' => $this->now(),
            ...$this->values($state),
        ]);
    }

    /**
     * @return array<string, int|null>
     */
    private function values(RecordState $state): array
    {
        return [
            'status' => $state->status,
            'assignee' => $state->assignee,
            'changed_at' => $state->changedAt,
            'changed_by' => $state->changedBy,
            'assigned_at' => $state->assignedAt,
            'assigned_by' => $state->assignedBy,
        ];
    }

    private function now(): int
    {
        return (int) $this->context->getPropertyFromAspect('date', 'timestamp');
    }
}

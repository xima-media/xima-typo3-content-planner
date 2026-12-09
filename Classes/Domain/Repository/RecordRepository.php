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

use Doctrine\DBAL\Exception;
use TYPO3\CMS\Core\Database\{Connection, ConnectionPool};
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Database\Query\Restriction\{EndTimeRestriction, HiddenRestriction, StartTimeRestriction};
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\PaginatedResult;
use Xima\XimaTypo3ContentPlanner\Utility\Data\{OverfetchPaginator, RecordRestrictionUtility};
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

use function array_slice;
use function count;
use function in_array;
use function intval;
use function is_array;

/**
 * RecordRepository.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class RecordRepository
{
    /**
     * Permission filtering happens in PHP after the query (see findAllByFilter()), so the SQL
     * LIMIT alone cannot guarantee $maxResults *visible* rows. This factor over-fetches beyond
     * the requested page size to leave enough headroom for rows the current backend user cannot
     * see. Bounded by FILTER_OVERFETCH_CAP so a large $maxResults cannot blow up the query.
     */
    /**
     * Default number of records per page, shared by every paged read here and by callers
     * that need to mirror it (see ChildCommentAggregationManager).
     */
    public const DEFAULT_PAGE_SIZE = 20;

    private const FILTER_OVERFETCH_FACTOR = 3;

    private const FILTER_OVERFETCH_CAP = 100;

    /**
     * If a whole batch turns out to be invisible, findAllByFilter() pulls the next one rather
     * than reporting a short page. This bounds that loop: with FILTER_OVERFETCH_CAP rows per
     * batch it inspects at most 1000 rows before giving up, so a pathological ratio of
     * invisible rows cannot turn a single request into an unbounded table scan.
     */
    private const FILTER_MAX_BATCHES = 10;

    /**
     * Allow-list for findAllByFilter()'s $sortField, mapping it to the output column to order
     * by. RecordFilterQuery selects both columns under these exact aliases, so either name is
     * valid regardless of which table a given row came from. A sort field must never be taken
     * from request input directly, only through this list. Site is deliberately not sortable this way: it is resolved
     * per-record in PHP via SiteFinder (see StatusItem::getSiteName()), not a column this query
     * has, and status/assignee are stored as UIDs that sort by insertion order, not by the
     * status title/assignee name a user actually sees - both would need a join to mean
     * anything, so only Title and Changed (CP-33 follow-up) are sortable for now.
     */
    private const SORTABLE_FIELDS = [
        'title' => 'title',
        'changed' => 'tstamp',
    ];

    public function __construct(
        private readonly ConnectionPool $connectionPool,
        private readonly RecordStateRepository $recordStates,
        private readonly RecordFilterQuery $filterQuery,
    ) {}

    /**
     * @param array<string, list<int>>|null $watchedRecords table => watched record UIDs, as returned by
     *                                                      {@see \Xima\XimaTypo3ContentPlanner\Service\WatcherService::getWatchedRecords()};
     *                                                      null leaves the result unfiltered by watcher state
     * @param int                           $offset         number of *visible* records to skip, for pagination beyond
     *                                                      the first page (see OverfetchPaginator::paginateBatched())
     * @param string                        $sortField      one of the keys of {@see self::SORTABLE_FIELDS}; an unknown value
     *                                                      falls back to 'changed', the pre-CP-33 default
     * @param string                        $sortDirection  'asc' or 'desc'; anything else falls back to 'desc'
     *
     * @return PaginatedResult<array<string, mixed>>
     *
     * @throws Exception
     */
    public function findAllByFilter(?string $search = null, ?int $status = null, ?int $assignee = null, ?string $type = null, ?bool $todo = null, int $maxResults = self::DEFAULT_PAGE_SIZE, bool $openComments = false, ?array $watchedRecords = null, int $offset = 0, string $sortField = 'changed', string $sortDirection = 'desc'): PaginatedResult
    {
        $batchSize = min($maxResults * self::FILTER_OVERFETCH_FACTOR, self::FILTER_OVERFETCH_CAP);
        $sortColumn = self::SORTABLE_FIELDS[$sortField] ?? self::SORTABLE_FIELDS['changed'];
        $direction = 'asc' === $sortDirection ? 'ASC' : 'DESC';
        $scan = $this->buildFilteredScan($batchSize, $search, $status, $assignee, $type, $todo, $openComments, $watchedRecords, $sortColumn, $direction);

        if (null === $scan) {
            return new PaginatedResult([], false);
        }

        return OverfetchPaginator::paginateBatched(
            fn (int $offset): array => $this->fetchScanBatch($scan, $offset),
            $maxResults,
            $batchSize,
            self::FILTER_MAX_BATCHES,
            static fn (array $record): bool => PermissionUtility::checkAccessForRecord((string) $record['tablename'], $record),
            $offset,
        );
    }

    /**
     * Number of records assigned to $assignee that the current backend user may see.
     *
     * Unlike findAllByFilter() this scans every batch (no FILTER_MAX_BATCHES bound), so the
     * figure is exact even when the first rows are invisible. The cost is one pass over the
     * assigned records, which is the point of a KPI count.
     *
     * @throws Exception
     */
    public function countVisibleByAssignee(int $assignee): int
    {
        $scan = $this->buildFilteredScan(self::FILTER_OVERFETCH_CAP, null, null, $assignee, null, null, false, null);

        if (null === $scan) {
            return 0;
        }

        $count = 0;

        // The visibility callback counts and always rejects, so no rows are collected in memory.
        OverfetchPaginator::paginateBatched(
            fn (int $offset): array => $this->fetchScanBatch($scan, $offset),
            \PHP_INT_MAX,
            self::FILTER_OVERFETCH_CAP,
            \PHP_INT_MAX,
            static function (array $record) use (&$count): bool {
                if (PermissionUtility::checkAccessForRecord((string) $record['tablename'], $record)) {
                    ++$count;
                }

                return false;
            },
        );

        return $count;
    }

    /**
     * Count records that carry a status, grouped by status uid, across all tracked tables.
     *
     * @return array<int, int> map of status uid => record count
     *
     * @throws Exception
     */
    public function countRecordsByStatus(): array
    {
        $counts = [];

        foreach (ExtensionUtility::getRecordTables() as $table) {
            // The default restrictions of the joined table apply: deleted, hidden and expired records do not count.
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable(Configuration::TABLE_RECORD_STATE);
            $expr = $queryBuilder->expr();
            $query = $queryBuilder
                ->select('s.status')
                ->addSelectLiteral('COUNT('.$queryBuilder->quoteIdentifier('s.uid').') AS record_count')
                ->from(Configuration::TABLE_RECORD_STATE, 's')
                ->innerJoin('s', $table, 't', $expr->eq('t.uid', $queryBuilder->quoteIdentifier('s.record_uid')))
                ->where(
                    $expr->eq('s.tablename', $queryBuilder->createNamedParameter($table)),
                    $expr->gt('s.status', 0),
                )
                ->groupBy('s.status');

            if (RecordRestrictionUtility::hasWorkspaceRestriction($table)) {
                $query->andWhere($expr->eq('t.t3ver_wsid', 0));
            }

            foreach ($query->executeQuery()->fetchAllAssociative() as $row) {
                $statusUid = (int) $row['status'];
                $counts[$statusUid] = ($counts[$statusUid] ?? 0) + (int) $row['record_count'];
            }
        }

        return $counts;
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws Exception
     */
    public function findByPid(string $table, ?int $pid = null, bool $orderByTstamp = true, bool $ignoreVisibilityRestriction = false): array
    {
        $queryBuilder = $this->queryBuilderFor($table, $ignoreVisibilityRestriction);

        $query = $queryBuilder
            ->select('uid', ExtensionUtility::getTitleField($table).' as title', Configuration::FIELD_COMMENTS)
            ->from($table)
            ->andWhere(
                $queryBuilder->expr()->in('uid', $this->recordStates->uidsSubSelect($queryBuilder, $table)),
            );

        RecordRestrictionUtility::applyLiveRestrictions($queryBuilder, $table);

        if ($orderByTstamp) {
            $query->addOrderBy('tstamp', 'DESC');
        }

        if ((bool) $pid) {
            $query->andWhere(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, Connection::PARAM_INT)),
            );
        }

        return $this->recordStates->mergeInto($table, $query->executeQuery()->fetchAllAssociative());
    }

    /**
     * @return array<string, mixed>|bool|null
     *
     * @throws Exception
     */
    public function findByUid(?string $table, ?int $uid, bool $ignoreVisibilityRestriction = false): array|bool|null
    {
        // Only registered content planner record tables may be queried through this method
        // (the table name flows into getQueryBuilderForTable()/getTitleField() from request
        // input). A null or empty table name is covered by the same check.
        if (null === $table || !in_array($table, ExtensionUtility::getRecordTables(), true)) {
            return null;
        }

        $queryBuilder = $this->queryBuilderFor($table, $ignoreVisibilityRestriction);

        $query = $queryBuilder
            ->select('uid', 'pid', ExtensionUtility::getTitleField($table).' as "title"', Configuration::FIELD_COMMENTS)
            ->from($table)
            ->andWhere(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)),
            );

        RecordRestrictionUtility::applyLiveRestrictions($queryBuilder, $table);

        $row = $query->executeQuery()->fetchAssociative();

        return false === $row ? false : $this->recordStates->mergeInto($table, [$row])[0];
    }

    /**
     * Find refs (table + uid) of child records living on a page (pid = $pageId) that have at
     * least one comment, across every registered record table - the same pid-generic lookup for
     * `tt_content` on a regular page and, say, `tx_news_domain_model_news` on a sysfolder page.
     * `pages` (the page itself, not a child of itself) and the folder status table (identified by
     * folder_identifier/storage_uid rather than uid+pid) are excluded (CP-29, #328).
     *
     * Deliberately queried per table with a portable QueryBuilder.
     *
     * @return PaginatedResult<array<string, mixed>>
     *
     * @throws Exception
     */
    public function findChildRecordRefsWithComments(int $pageId, int $maxResults = self::DEFAULT_PAGE_SIZE): PaginatedResult
    {
        $fetchLimit = min($maxResults * self::FILTER_OVERFETCH_FACTOR, self::FILTER_OVERFETCH_CAP);

        $rows = [];
        foreach ($this->getChildCommentTables() as $table) {
            $rows = array_merge($rows, $this->findChildRowsForTable($table, $pageId, $fetchLimit));
        }

        usort($rows, static fn (array $a, array $b): int => (int) $b['tstamp'] <=> (int) $a['tstamp']);
        $rows = array_slice($rows, 0, $fetchLimit);

        return OverfetchPaginator::paginate(
            $rows,
            $maxResults,
            static fn (array $record): bool => PermissionUtility::checkAccessForRecord((string) $record['tablename'], $record),
        );
    }

    /**
     * The page a content element (or any other record) lives on - used by
     * {@see \Xima\XimaTypo3ContentPlanner\Service\Notification\ContentChangeNotificationService}
     * (issue #309) to propagate a `tt_content` change to its parent page's watchers. Deliberately
     * skips {@see self::findByUid()}'s "must be a registered content planner table" guard: a
     * content element's page must resolve regardless of whether `tt_content` itself is currently
     * registered for status tracking, and ignores visibility restrictions for the same reason
     * {@see self::findByUid()} lets callers opt out of them - a hidden/timed content element still
     * changed, and its page's watchers still care.
     *
     * @throws Exception
     */
    public function findPidByUid(string $table, int $uid): ?int
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();

        $pid = $queryBuilder
            ->select('pid')
            ->from($table)
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne();

        return false !== $pid ? (int) $pid : null;
    }

    /**
     * Which of the given uids in $table currently exist and are not soft-deleted. Used by
     * {@see \Xima\XimaTypo3ContentPlanner\Service\Notification\Retention\NotificationRetentionService}
     * (issue #304) to detect orphaned watcher/notification rows for records that have since been
     * hard-deleted or (for tables with a TCA `deleted` column) soft-deleted.
     *
     * Deliberately not gated by {@see ExtensionUtility::getRecordTables()}
     * like {@see self::findByUid()}: a table can be de-registered from content planner tracking
     * (or an extension providing it removed) while old watcher/notification rows for it still
     * need cleaning up, and hidden/time-restricted records must still count as "existing" - only
     * `deleted` rows (or a genuinely absent table) are orphaned.
     *
     * @param list<int> $uids
     *
     * @return list<int>
     *
     * @throws Exception
     */
    public function existingUids(string $table, array $uids): array
    {
        if ([] === $uids || !is_array($GLOBALS['TCA'][$table] ?? null)) {
            return [];
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();

        $query = $queryBuilder
            ->select('uid')
            ->from($table)
            ->where(
                $queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)),
            );

        if ($this->hasDeletedRestriction($table)) {
            $query->andWhere($queryBuilder->expr()->eq('deleted', 0));
        }

        return array_map(intval(...), $query->executeQuery()->fetchFirstColumn());
    }

    /**
     * Raw-SQL write of the legacy status and assignee columns, bypassing the DataHandler.
     * Only {@see \Xima\XimaTypo3ContentPlanner\Service\RecordStateService::write()} may call it,
     * so the state table stays in step.
     *
     * @internal
     */
    public function updateStatusByUid(string $table, int $uid, ?int $status, int|bool|null $assignee = false): void
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder
            ->update($table)
            ->set(Configuration::FIELD_STATUS, $status)
            ->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)),
            );

        if (false !== $assignee) {
            $queryBuilder->set(Configuration::FIELD_ASSIGNEE, $assignee);
        }
        $queryBuilder->executeStatement();
    }

    /**
     * @throws Exception
     */
    public function updateCommentsRelationByRecord(string $table, int $uid): void
    {
        $commentRepository = GeneralUtility::makeInstance(CommentRepository::class);
        $commentCount = $commentRepository->countAllByRecord($uid, $table);

        $record = $this->findByUid($table, $uid, true);
        if ($record) {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
            $queryBuilder
                ->update($table)
                ->set(Configuration::FIELD_COMMENTS, $commentCount)
                ->where(
                    $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)),
                )
                ->executeStatement();
        }
    }

    /**
     * @return string[]
     */
    private function getChildCommentTables(): array
    {
        return array_values(array_diff(
            ExtensionUtility::getRecordTables(),
            ['pages', Configuration::TABLE_FOLDER],
        ));
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws Exception
     */
    private function findChildRowsForTable(string $table, int $pageId, int $limit): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $titleField = ExtensionUtility::getTitleField($table);

        $query = $queryBuilder
            ->select('uid', 'pid', 'tstamp', Configuration::FIELD_COMMENTS)
            ->addSelectLiteral($queryBuilder->quoteIdentifier($titleField).' AS title')
            ->addSelectLiteral($queryBuilder->quote($table).' AS tablename')
            ->from($table)
            ->where(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pageId, Connection::PARAM_INT)),
                $queryBuilder->expr()->gt(Configuration::FIELD_COMMENTS, $queryBuilder->createNamedParameter(0, Connection::PARAM_INT)),
            )
            ->orderBy('tstamp', 'DESC')
            ->setMaxResults($limit);

        if ($this->hasDeletedRestriction($table)) {
            $query->andWhere($queryBuilder->expr()->eq('deleted', 0));
        }

        return $this->recordStates->mergeInto($table, $query->executeQuery()->fetchAllAssociative());
    }

    /**
     * @param array<string, list<int>>|null $watchedRecords
     * @param 'title'|'tstamp'              $sortColumn     a value of {@see self::SORTABLE_FIELDS}, never request input
     * @param 'ASC'|'DESC'                  $direction
     *
     * @throws Exception
     */
    private function buildFilteredScan(int $batchSize, ?string $search, ?int $status, ?int $assignee, ?string $type, ?bool $todo, bool $openComments, ?array $watchedRecords, string $sortColumn = 'tstamp', string $direction = 'DESC'): ?QueryBuilder
    {
        // The primary sort column alone is not a total order, so paging by offset could drop or
        // repeat rows on ties. The query adds the table and uid as tie-breakers.
        return $this->filterQuery->build($search, $status, $assignee, $type, $todo, $openComments, $watchedRecords, $sortColumn, $direction)?->setMaxResults($batchSize);
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws Exception
     */
    private function fetchScanBatch(QueryBuilder $scan, int $offset): array
    {
        return $scan->setFirstResult($offset)->executeQuery()->fetchAllAssociative();
    }

    /**
     * A query builder for a record table, optionally seeing records the backend would normally
     * hide: a status is tracked on a record regardless of whether it is currently published, so
     * the callers that read status back have to reach disabled and time-restricted rows too.
     */
    private function queryBuilderFor(string $table, bool $ignoreVisibilityRestriction): QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);

        if ($ignoreVisibilityRestriction) {
            $queryBuilder->getRestrictions()->removeByType(HiddenRestriction::class);
            $queryBuilder->getRestrictions()->removeByType(StartTimeRestriction::class);
            $queryBuilder->getRestrictions()->removeByType(EndTimeRestriction::class);
        }

        return $queryBuilder;
    }

    /**
     * Check if a table has the deleted field restriction.
     * Tables like sys_file_metadata don't have a deleted field.
     */
    private function hasDeletedRestriction(string $table): bool
    {
        return isset($GLOBALS['TCA'][$table]['ctrl']['delete']);
    }
}

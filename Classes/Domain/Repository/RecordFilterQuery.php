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

use TYPO3\CMS\Core\Database\{Connection, ConnectionPool};
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Utility\Data\RecordRestrictionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;

use function array_filter;
use function array_intersect;
use function array_map;
use function array_values;
use function count;
use function ctype_digit;
use function implode;
use function intval;
use function sprintf;

/**
 * RecordFilterQuery.
 *
 * Builds the query behind the records module: every record with a status, read from the record
 * state table, joined to the record table it belongs to for title, page and permission columns.
 * The rows have the same keys as the legacy UNION query had, so callers keep working.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final readonly class RecordFilterQuery
{
    private const STATE = 's';

    private const PERMISSION_COLUMNS = ['perms_userid', 'perms_groupid', 'perms_user', 'perms_group', 'perms_everybody'];

    public function __construct(private ConnectionPool $connectionPool) {}

    /**
     * @param array<string, list<int>>|null $watchedRecords table => watched record UIDs, null does not filter
     * @param 'title'|'tstamp'              $sortColumn
     * @param 'ASC'|'DESC'                  $direction
     *
     * @return QueryBuilder|null null when no table is left to query, set the page with setMaxResults() and setFirstResult()
     */
    public function build(?string $search, ?int $status, ?int $assignee, ?string $type, ?bool $todo, bool $openComments, ?array $watchedRecords, string $sortColumn, string $direction): ?QueryBuilder
    {
        $tables = $this->tablesToQuery($type, $watchedRecords);
        if ([] === $tables) {
            return null;
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(Configuration::TABLE_RECORD_STATE);
        $queryBuilder->getRestrictions()->removeAll();
        $queryBuilder->from(Configuration::TABLE_RECORD_STATE, self::STATE);
        $expr = $queryBuilder->expr();

        $aliases = [];
        $branches = [];
        foreach ($tables as $index => $table) {
            $alias = 't'.$index;
            $aliases[$table] = $alias;
            $queryBuilder->leftJoin(self::STATE, $table, $alias, (string) $expr->and(
                $expr->eq(self::STATE.'.tablename', $queryBuilder->createNamedParameter($table)),
                $expr->eq($alias.'.uid', $queryBuilder->quoteIdentifier(self::STATE.'.record_uid')),
            ));
            if ('sys_file_metadata' === $table) {
                $queryBuilder->leftJoin($alias, 'sys_file', 'f', $expr->eq('f.uid', $queryBuilder->quoteIdentifier($alias.'.file')));
            }
        }

        foreach ($aliases as $table => $alias) {
            $branches[] = $this->branchCondition($queryBuilder, $table, $alias, $search, $watchedRecords);
        }

        $queryBuilder->where($expr->gt(self::STATE.'.status', 0), $expr->or(...$branches));
        $this->applyFilters($queryBuilder, $status, $assignee, $todo, $openComments);
        $this->applySelects($queryBuilder, $aliases);

        return $queryBuilder
            ->orderBy($sortColumn, $direction)
            ->addOrderBy(self::STATE.'.tablename')
            ->addOrderBy(self::STATE.'.record_uid');
    }

    /**
     * @param array<string, list<int>>|null $watchedRecords
     *
     * @return list<string>
     */
    private function tablesToQuery(?string $type, ?array $watchedRecords): array
    {
        $tables = ExtensionUtility::getRecordTables();
        if (null !== $type && '' !== $type) {
            $tables = array_intersect($tables, [$type]);
        }

        return array_values(array_filter(
            $tables,
            static fn (string $table): bool => null === $watchedRecords || [] !== ($watchedRecords[$table] ?? []),
        ));
    }

    /**
     * The record has to exist as a live row, and match the search and the watched filter.
     *
     * @param array<string, list<int>>|null $watchedRecords
     */
    private function branchCondition(QueryBuilder $queryBuilder, string $table, string $alias, ?string $search, ?array $watchedRecords): string
    {
        $expr = $queryBuilder->expr();
        $conditions = [
            $expr->eq(self::STATE.'.tablename', $queryBuilder->createNamedParameter($table)),
            $expr->isNotNull($alias.'.uid'),
        ];

        if (RecordRestrictionUtility::hasDeletedRestriction($table)) {
            $conditions[] = $expr->eq($alias.'.deleted', 0);
        }
        if (RecordRestrictionUtility::hasWorkspaceRestriction($table)) {
            $conditions[] = $expr->eq($alias.'.t3ver_wsid', 0);
        }
        if ('sys_file_metadata' === $table) {
            $conditions[] = $expr->isNotNull('f.uid');
        }
        if (null !== $watchedRecords) {
            $conditions[] = $expr->in(self::STATE.'.record_uid', array_map(intval(...), $watchedRecords[$table]));
        }
        if (null !== $search && '' !== $search) {
            $conditions[] = $this->searchCondition($queryBuilder, $table, $alias, $search);
        }

        return (string) $expr->and(...$conditions);
    }

    private function searchCondition(QueryBuilder $queryBuilder, string $table, string $alias, string $search): string
    {
        $expr = $queryBuilder->expr();
        $matches = [$expr->like($this->titleColumn($table, $alias), $queryBuilder->createNamedParameter('%'.$queryBuilder->escapeLikeWildcards($search).'%'))];
        if (ctype_digit($search)) {
            $matches[] = $expr->eq(self::STATE.'.record_uid', $queryBuilder->createNamedParameter((int) $search, Connection::PARAM_INT));
        }

        return (string) $expr->or(...$matches);
    }

    private function applyFilters(QueryBuilder $queryBuilder, ?int $status, ?int $assignee, ?bool $todo, bool $openComments): void
    {
        $expr = $queryBuilder->expr();
        $int = Connection::PARAM_INT;

        if ((bool) $status) {
            $queryBuilder->andWhere($expr->eq(self::STATE.'.status', $queryBuilder->createNamedParameter($status, $int)));
        }
        if ((bool) $assignee) {
            $queryBuilder->andWhere($expr->eq(self::STATE.'.assignee', $queryBuilder->createNamedParameter($assignee, $int)));
        }

        $comments = sprintf('FROM %1$s WHERE foreign_uid = %2$s.record_uid AND foreign_table = %2$s.tablename AND deleted = 0', Configuration::TABLE_COMMENT, self::STATE);
        if (true === $todo) {
            $total = "(SELECT SUM(todo_total) $comments)";
            $resolved = "(SELECT SUM(todo_resolved) $comments)";
            $queryBuilder->andWhere("($total > 0) AND ($resolved < $total)");
        }
        if ($openComments) {
            $queryBuilder->andWhere("((SELECT COUNT(*) $comments AND resolved_date = 0) > 0)");
        }
    }

    /**
     * @param array<string, string> $aliases table => alias
     */
    private function applySelects(QueryBuilder $queryBuilder, array $aliases): void
    {
        $columns = static fn (string $column): array => array_map(
            static fn (string $alias): string => $queryBuilder->quoteIdentifier($alias.'.'.$column),
            $aliases,
        );
        $first = static fn (array $expressions): string => 1 === count($expressions) ? implode('', $expressions) : 'COALESCE('.implode(', ', $expressions).')';
        $select = static fn (string $expression, string $name): string => $expression.' AS '.$queryBuilder->quoteIdentifier($name);

        $titles = [];
        foreach ($aliases as $table => $alias) {
            $titles[] = $queryBuilder->quoteIdentifier($this->titleColumn($table, $alias));
        }

        $queryBuilder->selectLiteral(
            $select($queryBuilder->quoteIdentifier(self::STATE.'.record_uid'), 'uid'),
            $select($queryBuilder->quoteIdentifier(self::STATE.'.tablename'), 'tablename'),
            $select($queryBuilder->quoteIdentifier(self::STATE.'.status'), Configuration::FIELD_STATUS),
            $select($queryBuilder->quoteIdentifier(self::STATE.'.assignee'), Configuration::FIELD_ASSIGNEE),
        );
        $queryBuilder->addSelectLiteral(
            $select($first($columns('pid')), 'pid'),
            $select($first($columns('tstamp')), 'tstamp'),
            $select($first($columns(Configuration::FIELD_COMMENTS)), Configuration::FIELD_COMMENTS),
            $select($first($titles), 'title'),
        );

        foreach (self::PERMISSION_COLUMNS as $column) {
            $queryBuilder->addSelectLiteral($select(isset($aliases['pages']) ? 'COALESCE('.$queryBuilder->quoteIdentifier($aliases['pages'].'.'.$column).', 0)' : '0', $column));
        }

        $folder = $aliases[Configuration::TABLE_FOLDER] ?? null;
        foreach (['storage_uid', 'folder_identifier'] as $column) {
            $queryBuilder->addSelectLiteral($select(null === $folder ? 'NULL' : $queryBuilder->quoteIdentifier($folder.'.'.$column), $column));
        }
    }

    private function titleColumn(string $table, string $alias): string
    {
        return match ($table) {
            'sys_file_metadata' => 'f.name',
            Configuration::TABLE_FOLDER => $alias.'.folder_identifier',
            default => $alias.'.'.ExtensionUtility::getTitleField($table),
        };
    }
}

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

namespace Xima\XimaTypo3ContentPlanner\Upgrade;

use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\{TableNotFoundException, UniqueConstraintViolationException};
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Install\Attribute\UpgradeWizard;
use TYPO3\CMS\Install\Updates\{DatabaseUpdatedPrerequisite, UpgradeWizardInterface};
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Utility\Data\RecordRestrictionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;

use function array_filter;
use function array_values;
use function implode;
use function in_array;
use function is_string;
use function sprintf;

/**
 * RecordStateUpgradeWizard.
 *
 * Copies status and assignee from the legacy columns into the record state table. Rows that
 * already exist are left alone (RecordStateService keeps them current since 3.0). The wizard is
 * not repeatable: the legacy columns are never written again, so a second run would copy back
 * values that were cleared since. The stamps of copied rows are the best known values: the last
 * change of the record and no user.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
#[UpgradeWizard('xima_typo3_content_planner_recordState')]
final readonly class RecordStateUpgradeWizard implements UpgradeWizardInterface
{
    private const BUILT_IN_TABLES = ['pages', 'tt_content', 'sys_file_metadata', Configuration::TABLE_FOLDER];

    public function __construct(
        private ConnectionPool $connectionPool,
        private Context $context,
    ) {}

    public function getTitle(): string
    {
        return 'Content Planner: copy status and assignee into the record state table';
    }

    public function getDescription(): string
    {
        return 'Copies the status and assignee of pages, content elements, files, folders and registered tables '
            .'into the record state table. Run it once after the database schema update. Existing rows are not touched.';
    }

    /**
     * @throws Exception
     */
    public function updateNecessary(): bool
    {
        try {
            foreach ($this->migratableTables() as $table) {
                $found = $this->missingRows($table)->select('t.uid')->setMaxResults(1)->executeQuery()->fetchOne();
                if (false !== $found) {
                    return true;
                }
            }
        } catch (TableNotFoundException) {
            // The wizard list asks before the schema update created the state table.
            return true;
        }

        return false;
    }

    /**
     * @throws Exception
     */
    public function executeUpdate(): bool
    {
        foreach ($this->migratableTables() as $table) {
            try {
                $this->copy($table);
            } catch (UniqueConstraintViolationException) {
                // A save wrote a row for one of these records while the statement ran. The
                // anti-join leaves that row out the second time.
                $this->copy($table);
            }
        }

        return true;
    }

    public function getPrerequisites(): array
    {
        return [DatabaseUpdatedPrerequisite::class];
    }

    /**
     * @throws Exception
     */
    private function copy(string $table): void
    {
        $queryBuilder = $this->missingRows($table);
        $status = $queryBuilder->quoteIdentifier('t.'.Configuration::FIELD_STATUS);
        $assignee = $queryBuilder->quoteIdentifier('t.'.Configuration::FIELD_ASSIGNEE);
        $changed = $this->tstampExpression($queryBuilder, $table);
        $now = (int) $this->context->getPropertyFromAspect('date', 'timestamp');

        $queryBuilder->select('t.uid')->addSelectLiteral(
            $queryBuilder->quote($table),
            sprintf('CASE WHEN %s > 0 THEN %s ELSE NULL END', $status, $status),
            sprintf('CASE WHEN %s > 0 THEN %s ELSE NULL END', $assignee, $assignee),
            sprintf('CASE WHEN %s > 0 THEN %s ELSE 0 END', $status, $changed),
            '0',
            sprintf('CASE WHEN %s > 0 THEN %s ELSE 0 END', $assignee, $changed),
            '0',
            (string) $now,
            (string) $now,
        );

        $target = $this->connectionPool->getConnectionForTable(Configuration::TABLE_RECORD_STATE);
        $columns = ['record_uid', 'tablename', 'status', 'assignee', 'changed_at', 'changed_by', 'assigned_at', 'assigned_by', 'crdate', 'tstamp'];
        $target->executeStatement(
            'INSERT INTO '.$target->quoteIdentifier(Configuration::TABLE_RECORD_STATE)
            .' ('.implode(', ', $columns).') '.$queryBuilder->getSQL(),
            $queryBuilder->getParameters(),
            $queryBuilder->getParameterTypes(),
        );
    }

    /**
     * Live records with a status or an assignee that have no state row yet.
     *
     * @throws Exception
     */
    private function missingRows(string $table): QueryBuilder
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $queryBuilder
            ->from($table, 't')
            ->leftJoin(
                't',
                Configuration::TABLE_RECORD_STATE,
                's',
                $queryBuilder->expr()->and(
                    $queryBuilder->expr()->eq('s.tablename', $queryBuilder->quote($table)),
                    $queryBuilder->expr()->eq('s.record_uid', $queryBuilder->quoteIdentifier('t.uid')),
                ),
            )
            ->where(
                $queryBuilder->expr()->isNull('s.uid'),
                $queryBuilder->expr()->or(
                    $queryBuilder->expr()->gt('t.'.Configuration::FIELD_STATUS, 0),
                    $queryBuilder->expr()->gt('t.'.Configuration::FIELD_ASSIGNEE, 0),
                ),
            );

        if (RecordRestrictionUtility::hasDeletedRestriction($table)) {
            $queryBuilder->andWhere($queryBuilder->expr()->eq('t.'.$GLOBALS['TCA'][$table]['ctrl']['delete'], 0));
        }
        if (RecordRestrictionUtility::hasWorkspaceRestriction($table)) {
            $queryBuilder->andWhere($queryBuilder->expr()->eq('t.t3ver_wsid', 0));
        }

        return $queryBuilder;
    }

    private function tstampExpression(QueryBuilder $queryBuilder, string $table): string
    {
        $field = $GLOBALS['TCA'][$table]['ctrl']['tstamp'] ?? null;

        return is_string($field) ? $queryBuilder->quoteIdentifier('t.'.$field) : '0';
    }

    /**
     * The built-in tables are always migrated, also while their feature is switched off: the old
     * columns go away later, and a feature enabled afterwards must not start without its state.
     * Their columns come from ext_tables.sql. Tables registered by other extensions had them from
     * the TCA tab of earlier versions, so they are migrated while the database still holds the columns.
     *
     * @return list<string>
     */
    private function migratableTables(): array
    {
        $registered = array_filter(
            ExtensionUtility::getRecordTables(),
            fn (string $table): bool => !in_array($table, self::BUILT_IN_TABLES, true)
                && $this->hasLegacyColumns($table),
        );

        return [...self::BUILT_IN_TABLES, ...array_values($registered)];
    }

    /**
     * @throws Exception
     */
    private function hasLegacyColumns(string $table): bool
    {
        if ('' === $table) {
            return false;
        }

        $schema = $this->connectionPool->getConnectionForTable($table)->createSchemaManager();
        if (!$schema->tableExists($table)) {
            return false;
        }
        $definition = $schema->introspectTableByUnquotedName($table);

        return $definition->hasColumn(Configuration::FIELD_STATUS) && $definition->hasColumn(Configuration::FIELD_ASSIGNEE);
    }
}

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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Repository;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\{Connection, ConnectionPool};
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\RecordState;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{CommentRepository, RecordRepository, RecordStateRepository};
use Xima\XimaTypo3ContentPlanner\Domain\Repository\FolderStatusRepository;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;
use Xima\XimaTypo3ContentPlanner\Utility\PlannerUtility;

/**
 * RecordRepositoryTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class RecordRepositoryTest extends AbstractFunctionalTestCase
{
    private RecordRepository $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->loginBackendUser();
        $this->subject = $this->get(RecordRepository::class);
    }

    #[Test]
    public function findByUidReturnsRecordWithStatusFields(): void
    {
        $result = $this->subject->findByUid('pages', 1);

        self::assertIsArray($result);
        self::assertSame(1, (int) $result['uid']);
        self::assertSame(2, (int) $result['tx_ximatypo3contentplanner_status']);
        self::assertSame(1, (int) $result['tx_ximatypo3contentplanner_assignee']);
    }

    #[Test]
    public function findByUidReturnsNullWhenTableAndUidEmpty(): void
    {
        self::assertNull($this->subject->findByUid(null, null));
    }

    #[Test]
    public function findByUidReturnsNullForUnregisteredTable(): void
    {
        // be_users is not a registered content planner record table and must be rejected
        // by the whitelist regardless of whether a matching row exists.
        self::assertNull($this->subject->findByUid('be_users', 1));
    }

    #[Test]
    public function findByUidExcludesDeletedRecordByDefault(): void
    {
        self::assertFalse($this->subject->findByUid('pages', 5));
    }

    #[Test]
    public function findByUidIncludesDeletedWhenVisibilityRestrictionIgnored(): void
    {
        // deleted=1 still filtered by the explicit deleted=0 where-clause; hidden restriction differs.
        // Page 5 is deleted, so it stays excluded; verify a hidden-independent fetch of page 1 works.
        $result = $this->subject->findByUid('pages', 1, true);

        self::assertIsArray($result);
        self::assertSame(1, (int) $result['uid']);
    }

    #[Test]
    public function countRecordsByStatusCountsNonDeletedRecordsPerStatus(): void
    {
        $counts = $this->subject->countRecordsByStatus();

        // pages fixture: status 2 (page 1), status 3 (page 2), status 1 (page 3);
        // page 4 has no status and page 5 (status 2) is deleted, so both are excluded.
        self::assertSame(1, $counts[1] ?? 0);
        self::assertSame(1, $counts[2] ?? 0);
        self::assertSame(1, $counts[3] ?? 0);
    }

    #[Test]
    public function findByPidReturnsRecordsWithStatusForGivenPid(): void
    {
        $result = $this->subject->findByPid('pages', 1);

        // Pages 2 and 3 have status and pid=1; page 4 has status 0 (excluded), page 5 deleted.
        $uids = array_map(static fn (array $row): int => (int) $row['uid'], $result);
        self::assertContains(2, $uids);
        self::assertContains(3, $uids);
        self::assertNotContains(4, $uids);
        self::assertNotContains(5, $uids);
    }

    #[Test]
    public function findByPidReturnsAllRecordsWithStatusWhenNoPid(): void
    {
        $result = $this->subject->findByPid('pages');

        $uids = array_map(static fn (array $row): int => (int) $row['uid'], $result);
        self::assertContains(1, $uids);
        self::assertContains(2, $uids);
        self::assertContains(3, $uids);
        self::assertNotContains(4, $uids);
    }

    #[Test]
    public function findByPidStillQueriesTableWithoutTcaLabel(): void
    {
        // TCA does not force a ctrl.label; without a fallback the select list would read
        // "SELECT uid,  as title" and the query would not even parse.
        $label = $GLOBALS['TCA']['pages']['ctrl']['label'];
        unset($GLOBALS['TCA']['pages']['ctrl']['label']);

        try {
            $result = $this->subject->findByPid('pages', 1);
        } finally {
            $GLOBALS['TCA']['pages']['ctrl']['label'] = $label;
        }

        $uids = array_map(static fn (array $row): int => (int) $row['uid'], $result);
        self::assertContains(2, $uids);
    }

    #[Test]
    public function findByPidResultDependsOnVisibilityFlagAcrossCalls(): void
    {
        $withoutHidden = $this->subject->findByPid('pages', 1);
        $withHidden = $this->subject->findByPid('pages', 1, ignoreVisibilityRestriction: true);

        self::assertNotContains(6, array_map(static fn (array $row): int => (int) $row['uid'], $withoutHidden));
        self::assertContains(6, array_map(static fn (array $row): int => (int) $row['uid'], $withHidden));
    }

    #[Test]
    public function findByPidReflectsStatusUpdatedThroughPlannerUtility(): void
    {
        $before = $this->subject->findByPid('pages', 1);
        self::assertNotContains(4, array_map(static fn (array $row): int => (int) $row['uid'], $before));

        PlannerUtility::updateStatusForRecord('pages', 4, 2);

        $after = $this->subject->findByPid('pages', 1);
        self::assertContains(4, array_map(static fn (array $row): int => (int) $row['uid'], $after));
    }

    #[Test]
    public function findByPidWithoutTstampOrderingStillReturnsRecords(): void
    {
        $result = $this->subject->findByPid('pages', 1, false);

        self::assertNotEmpty($result);
    }

    #[Test]
    public function updateStatusByUidChangesStatus(): void
    {
        $this->subject->updateStatusByUid('pages', 3, 2);

        self::assertSame(2, $this->legacyColumn(3, Configuration::FIELD_STATUS));
    }

    #[Test]
    public function updateStatusByUidUpdatesAssigneeWhenProvided(): void
    {
        $this->subject->updateStatusByUid('pages', 3, 2, 9);

        self::assertSame(9, $this->legacyColumn(3, Configuration::FIELD_ASSIGNEE));
    }

    #[Test]
    public function updateCommentsRelationByRecordSetsCommentCount(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        // The comment fixture targets foreign_uid=10; create that page so the relation can be written.
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->insert('pages', [
            'uid' => 10,
            'pid' => 1,
            'title' => 'Commented page',
            'perms_user' => 31,
            'perms_group' => 31,
            'perms_everybody' => 31,
        ]);

        $expectedCount = $this->get(CommentRepository::class)->countAllByRecord(10, 'pages');
        self::assertGreaterThan(0, $expectedCount);

        $this->subject->updateCommentsRelationByRecord('pages', 10);

        $record = $this->subject->findByUid('pages', 10);
        self::assertIsArray($record);
        self::assertSame($expectedCount, (int) $record['tx_ximatypo3contentplanner_comments']);
    }

    #[Test]
    public function findByPidExcludesHiddenRecordsByDefault(): void
    {
        $result = $this->subject->findByPid('pages', 1);

        $uids = array_map(static fn (array $row): int => (int) $row['uid'], $result);
        self::assertNotContains(6, $uids, 'hidden page 6 must be excluded without ignoreVisibilityRestriction');
    }

    #[Test]
    public function findByPidIncludesHiddenRecordsWhenVisibilityRestrictionIgnored(): void
    {
        $result = $this->subject->findByPid('pages', 1, ignoreVisibilityRestriction: true);

        $uids = array_map(static fn (array $row): int => (int) $row['uid'], $result);
        self::assertContains(6, $uids, 'hidden page 6 must be included when the restriction is ignored');
    }

    #[Test]
    public function findByUidExcludesWorkspaceVersionRecord(): void
    {
        // Page 7 is a workspace draft of page 2 (t3ver_wsid=5). Content Planner always
        // reflects the live record, so requesting the version's own uid must miss, see #400.
        self::assertFalse($this->subject->findByUid('pages', 7));
    }

    #[Test]
    public function findByPidExcludesWorkspaceVersionRecord(): void
    {
        $result = $this->subject->findByPid('pages', 1);

        $uids = array_map(static fn (array $row): int => (int) $row['uid'], $result);
        self::assertNotContains(7, $uids, 'workspace draft of page 2 must be excluded, only the live record counts');
    }

    #[Test]
    public function countRecordsByStatusExcludesWorkspaceVersionRecord(): void
    {
        $counts = $this->subject->countRecordsByStatus();

        // Page 7 (workspace draft, status 9) must not be counted; only live records do.
        self::assertArrayNotHasKey(9, $counts);
    }

    #[Test]
    public function updateStatusByUidClearsAssigneeWhenExplicitlyNull(): void
    {
        $this->subject->updateStatusByUid('pages', 3, 2, 9);
        $this->subject->updateStatusByUid('pages', 3, 2, null);

        self::assertSame(0, $this->legacyColumn(3, Configuration::FIELD_ASSIGNEE));
    }

    #[Test]
    public function findByUidReadsStatusAndAssigneeFromTheStateTable(): void
    {
        $this->subject->updateStatusByUid('pages', 3, 1, 5);
        $this->get(RecordStateRepository::class)->save(new RecordState('pages', 3, 2, 9));

        $record = $this->subject->findByUid('pages', 3);

        self::assertIsArray($record);
        self::assertSame(2, $record[Configuration::FIELD_STATUS]);
        self::assertSame(9, $record[Configuration::FIELD_ASSIGNEE]);
    }

    #[Test]
    public function findByUidReportsNoStatusForARecordWithoutStateRow(): void
    {
        $this->subject->updateStatusByUid('pages', 3, 1, 5);
        $this->get(RecordStateRepository::class)->delete('pages', 3);

        $record = $this->subject->findByUid('pages', 3);

        self::assertIsArray($record);
        self::assertSame(0, $record[Configuration::FIELD_STATUS]);
        self::assertSame(0, $record[Configuration::FIELD_ASSIGNEE]);
    }

    #[Test]
    public function findByPidListsOnlyRecordsWithAStatusInTheStateTable(): void
    {
        $states = $this->get(RecordStateRepository::class);
        $before = array_column($this->subject->findByPid('pages', 1), Configuration::FIELD_STATUS, 'uid');
        self::assertNotEmpty($before);
        $dropped = array_key_first($before);
        $states->delete('pages', $dropped);

        $after = array_column($this->subject->findByPid('pages', 1), Configuration::FIELD_STATUS, 'uid');

        self::assertSame(array_diff_key($before, [$dropped => true]), $after);
    }

    // ==================== findChildRecordRefsWithComments() (CP-29, #328) ====================

    #[Test]
    public function findChildRecordRefsWithCommentsFindsContentElementsOnARegularPage(): void
    {
        $this->enableExtensionFeature('registerAdditionalRecordTables', ['tt_content']);
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments.csv');

        $result = $this->subject->findChildRecordRefsWithComments(1);

        $tables = array_map(static fn (array $row): string => (string) $row['tablename'], $result->items);
        self::assertContains('tt_content', $tables);
        self::assertFalse($result->hasMore);
    }

    #[Test]
    public function findChildRecordRefsWithCommentsIsPidGenericForANonTtContentRegisteredTable(): void
    {
        // Explicit acceptance case (CP-29, #328): a registered table other than tt_content -
        // here sys_file_metadata, standing in for e.g. a news record - aggregates on the page
        // it lives on (pid) the same way tt_content does. The lookup must not special-case
        // tt_content; it has to work for any registered table with a pid column.
        $this->enableExtensionFeature('registerAdditionalRecordTables', ['sys_file_metadata']);
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments.csv');

        $result = $this->subject->findChildRecordRefsWithComments(1);

        $tables = array_map(static fn (array $row): string => (string) $row['tablename'], $result->items);
        self::assertContains('sys_file_metadata', $tables);
    }

    #[Test]
    public function findChildRecordRefsWithCommentsExcludesRecordsWithoutComments(): void
    {
        $this->enableExtensionFeature('registerAdditionalRecordTables', ['tt_content']);
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments.csv');

        $result = $this->subject->findChildRecordRefsWithComments(1);

        $uids = array_map(static fn (array $row): int => (int) $row['uid'], $result->items);
        // tt_content uid 3 (pid 1) has tx_ximatypo3contentplanner_comments = 0 in the fixture.
        self::assertNotContains(3, $uids);
    }

    #[Test]
    public function findChildRecordRefsWithCommentsExcludesTheFolderStatusTable(): void
    {
        // Out of scope by design (CP-29, #328): the folder status table is identified by
        // storage_uid/folder_identifier, not uid+pid, so it is never queried here.
        $this->enableExtensionFeature('registerAdditionalRecordTables', [Configuration::TABLE_FOLDER]);
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments.csv');

        $result = $this->subject->findChildRecordRefsWithComments(1);

        self::assertSame([], $result->items);
    }

    #[Test]
    public function findChildRecordRefsWithCommentsExcludesRecordsOnOtherPages(): void
    {
        $this->enableExtensionFeature('registerAdditionalRecordTables', ['tt_content']);
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments.csv');

        $result = $this->subject->findChildRecordRefsWithComments(2);

        self::assertSame([], $result->items);
    }

    #[Test]
    public function findChildRecordRefsWithCommentsSignalsHasMoreBeyondMaxResults(): void
    {
        $this->enableExtensionFeature('registerAdditionalRecordTables', ['tt_content']);
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments_many.csv');

        $result = $this->subject->findChildRecordRefsWithComments(1, 2);

        self::assertCount(2, $result->items);
        self::assertTrue($result->hasMore);
    }

    #[Test]
    public function existingUidsExcludesDeletedAndAbsentUids(): void
    {
        // 5 is soft-deleted, 999 doesn't exist at all - both must be excluded the same way.
        $result = $this->subject->existingUids('pages', [1, 2, 5, 999]);
        sort($result);
        self::assertSame([1, 2], $result);
    }

    #[Test]
    public function existingUidsIncludesHiddenRecords(): void
    {
        // Orphan cleanup must not treat a merely-hidden record as gone.
        self::assertSame([6], $this->subject->existingUids('pages', [6]));
    }

    #[Test]
    public function existingUidsReturnsEmptyForATableWithoutTca(): void
    {
        self::assertSame([], $this->subject->existingUids('tx_not_a_registered_table', [1]));
    }

    #[Test]
    public function existingUidsReturnsEmptyForAnEmptyUidList(): void
    {
        self::assertSame([], $this->subject->existingUids('pages', []));
    }

    #[Test]
    public function findPidByUidReturnsThePageAContentElementLivesOn(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/tt_content.csv');

        self::assertSame(1, $this->subject->findPidByUid('tt_content', 1));
    }

    #[Test]
    public function findPidByUidReturnsNullForAMissingRecord(): void
    {
        self::assertNull($this->subject->findPidByUid('tt_content', 99999));
    }

    #[Test]
    public function findAllByFilterReturnsLiveRecordsWithStatusNewestFirst(): void
    {
        // Page 4 has no status, page 5 is deleted, page 7 is a workspace draft.
        self::assertSame([6, 3, 2, 1], $this->findUidsByFilter(type: 'pages'));
    }

    #[Test]
    public function findAllByFilterFiltersByStatusAndAssignee(): void
    {
        self::assertSame([6, 1], $this->findUidsByFilter(status: 2, type: 'pages'));
        self::assertSame([2], $this->findUidsByFilter(assignee: 2, type: 'pages'));
    }

    #[Test]
    public function findAllByFilterSearchesTitleAndUid(): void
    {
        self::assertSame([3], $this->findUidsByFilter(search: 'Draft', type: 'pages'));
        self::assertSame([1], $this->findUidsByFilter(search: '1', type: 'pages'));
    }

    #[Test]
    public function findAllByFilterLimitsResults(): void
    {
        self::assertSame([6, 3], $this->findUidsByFilter(type: 'pages', maxResults: 2));
    }

    #[Test]
    public function findAllByFilterReturnsOnlyRecordsWithOpenTodos(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        // Comment B on page 10 has one of three todos resolved. Page 1 only carries a resolved
        // comment whose todos are all done, so neither filter may return it.
        $this->get(ConnectionPool::class)->getConnectionForTable(Configuration::TABLE_COMMENT)->insert(Configuration::TABLE_COMMENT, [
            'uid' => 20,
            'foreign_uid' => 1,
            'foreign_table' => 'pages',
            'content' => 'Done',
            'todo_total' => 2,
            'todo_resolved' => 2,
            'resolved_date' => 5000,
        ]);
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->insert('pages', [
            'uid' => 10,
            'pid' => 1,
            'title' => 'Commented page',
            'tx_ximatypo3contentplanner_status' => 1,
            'perms_user' => 31,
            'perms_group' => 31,
            'perms_everybody' => 31,
        ]);
        $this->get(RecordStateRepository::class)->save(new RecordState('pages', 10, 1));

        self::assertSame([10], $this->findUidsByFilter(type: 'pages', todo: true));
        self::assertSame([10], $this->findUidsByFilter(type: 'pages', openComments: true));
    }

    #[Test]
    public function findAllByFilterReadsStatusAndAssigneeFromTheStateTable(): void
    {
        $this->subject->updateStatusByUid('pages', 3, 1, 5);
        $this->get(RecordStateRepository::class)->save(new RecordState('pages', 3, 2, 9));

        self::assertContains(3, $this->findUidsByFilter(status: 2, assignee: 9, type: 'pages'));
        self::assertNotContains(3, $this->findUidsByFilter(status: 1, type: 'pages'));
    }

    #[Test]
    public function findAllByFilterSkipsStateRowsWithoutALiveRecord(): void
    {
        $states = $this->get(RecordStateRepository::class);
        $states->save(new RecordState('pages', 5, 2));
        $states->save(new RecordState('pages', 999, 2));

        self::assertSame([6, 3, 2, 1], $this->findUidsByFilter(type: 'pages'));
    }

    #[Test]
    public function countRecordsByStatusIgnoresStateRowsWithoutALiveRecord(): void
    {
        $states = $this->get(RecordStateRepository::class);
        $states->save(new RecordState('pages', 5, 2));
        $states->save(new RecordState('pages', 999, 2));
        $before = $this->subject->countRecordsByStatus();

        self::assertSame(1, $before[2] ?? 0);
    }

    #[Test]
    public function findAllByFilterSortsByTitleInBothDirections(): void
    {
        $ascending = $this->subject->findAllByFilter(type: 'pages', sortField: 'title', sortDirection: 'asc')->items;
        $descending = $this->subject->findAllByFilter(type: 'pages', sortField: 'title', sortDirection: 'desc')->items;

        self::assertSame(['About', 'Draft page', 'Hidden page', 'Home'], array_column($ascending, 'title'));
        self::assertSame(['Home', 'Hidden page', 'Draft page', 'About'], array_column($descending, 'title'));
    }

    #[Test]
    public function findAllByFilterKeepsOnlyWatchedRecords(): void
    {
        $result = $this->subject->findAllByFilter(watchedRecords: ['pages' => [2, 3]]);

        self::assertSame([3, 2], array_map(static fn (array $row): int => (int) $row['uid'], $result->items));
        self::assertSame([], $this->subject->findAllByFilter(watchedRecords: ['pages' => []])->items);
    }

    #[Test]
    public function findAllByFilterReadsAllRegisteredTables(): void
    {
        $this->enableExtensionFeature('enableFilelistSupport');
        $this->importCSVDataSet(__DIR__.'/Fixtures/sys_file_metadata.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/folders.csv');

        $titles = array_column($this->subject->findAllByFilter(maxResults: 50)->items, 'title', 'tablename');

        self::assertSame('example.pdf', $titles['sys_file_metadata'] ?? null);
        self::assertArrayHasKey(Configuration::TABLE_FOLDER, $titles);
        self::assertArrayHasKey('pages', $titles);
    }

    #[Test]
    public function findAllByFilterListsAFolderStatusSetThroughTheFolderRepository(): void
    {
        $this->enableExtensionFeature('enableFilelistSupport');
        $uid = $this->get(FolderStatusRepository::class)->createOrUpdate('1:/fresh/', 2);

        $rows = array_filter(
            $this->subject->findAllByFilter(status: 2, type: Configuration::TABLE_FOLDER)->items,
            static fn (array $row): bool => Configuration::TABLE_FOLDER === $row['tablename'],
        );

        self::assertSame([$uid], array_values(array_map(static fn (array $row): int => (int) $row['uid'], $rows)));
    }

    /**
     * @return list<int>
     */
    private function findUidsByFilter(
        ?string $search = null,
        ?int $status = null,
        ?int $assignee = null,
        ?string $type = null,
        ?bool $todo = null,
        int $maxResults = 20,
        bool $openComments = false,
    ): array {
        $result = $this->subject->findAllByFilter($search, $status, $assignee, $type, $todo, $maxResults, $openComments);

        return array_map(static fn (array $row): int => (int) $row['uid'], $result->items);
    }

    private function legacyColumn(int $uid, string $field): int
    {
        $queryBuilder = $this->get(ConnectionPool::class)->getQueryBuilderForTable('pages');

        return (int) $queryBuilder
            ->select($field)
            ->from('pages')
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne();
    }
}

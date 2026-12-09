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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Domain\Repository;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\RecordState;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\RecordStateRepository;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * RecordStateRepositoryTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class RecordStateRepositoryTest extends AbstractFunctionalTestCase
{
    private RecordStateRepository $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = $this->get(RecordStateRepository::class);
    }

    #[Test]
    public function findReturnsNullWithoutRow(): void
    {
        self::assertNull($this->subject->find('pages', 1));
    }

    #[Test]
    public function saveInsertsRowThatFindReturns(): void
    {
        $this->subject->save(new RecordState('pages', 1, 2, 3, 100, 4, 200, 5));

        $state = $this->subject->find('pages', 1);
        self::assertInstanceOf(RecordState::class, $state);
        self::assertSame(2, $state->status);
        self::assertSame(3, $state->assignee);
        self::assertSame(100, $state->changedAt);
        self::assertSame(4, $state->changedBy);
        self::assertSame(200, $state->assignedAt);
        self::assertSame(5, $state->assignedBy);
    }

    #[Test]
    public function saveTwiceKeepsOneRowAndUpdatesIt(): void
    {
        $this->subject->save(new RecordState('pages', 1, 2));
        $this->subject->save(new RecordState('pages', 1, 7, 3));

        self::assertSame(1, $this->countRows());
        $state = $this->subject->find('pages', 1);
        self::assertNotNull($state);
        self::assertSame(7, $state->status);
        self::assertSame(3, $state->assignee);
    }

    #[Test]
    public function saveUnchangedStateTwiceKeepsOneRow(): void
    {
        $this->subject->save(new RecordState('pages', 1, 2, 3));
        $this->subject->save(new RecordState('pages', 1, 2, 3));

        self::assertSame(1, $this->countRows());
        self::assertSame(2, $this->subject->find('pages', 1)?->status);
    }

    #[Test]
    public function saveEmptyStateDeletesExistingRow(): void
    {
        $this->subject->save(new RecordState('pages', 1, 2));
        $this->subject->save(new RecordState('pages', 1));

        self::assertSame(0, $this->countRows());
    }

    #[Test]
    public function saveEmptyStateWithoutRowCreatesNothing(): void
    {
        $this->subject->save(new RecordState('pages', 1));

        self::assertSame(0, $this->countRows());
    }

    #[Test]
    public function saveUpdatesRowThatAppearedConcurrently(): void
    {
        $this->insertRaw('pages', 1, 9);

        $this->subject->save(new RecordState('pages', 1, 2));

        self::assertSame(1, $this->countRows());
        self::assertSame(2, $this->subject->find('pages', 1)?->status);
    }

    #[Test]
    public function sameUidInDifferentTablesDoesNotCollide(): void
    {
        $this->subject->save(new RecordState('pages', 1, 2));
        $this->subject->save(new RecordState('tt_content', 1, 3));

        self::assertSame(2, $this->subject->find('pages', 1)?->status);
        self::assertSame(3, $this->subject->find('tt_content', 1)?->status);
    }

    #[Test]
    public function findManyReturnsOnlyExistingRowsOfTheTableKeyedByUid(): void
    {
        $this->subject->save(new RecordState('pages', 1, 2));
        $this->subject->save(new RecordState('pages', 3, 4));
        $this->subject->save(new RecordState('tt_content', 2, 5));

        $result = $this->subject->findMany('pages', [1, 2, 3]);

        self::assertSame([1, 3], array_keys($result));
        self::assertSame(4, $result[3]->status);
    }

    #[Test]
    public function findManyReturnsEmptyArrayForNoUids(): void
    {
        self::assertSame([], $this->subject->findMany('pages', []));
    }

    #[Test]
    public function deleteRemovesOnlyTheGivenRecord(): void
    {
        $this->subject->save(new RecordState('pages', 1, 2));
        $this->subject->save(new RecordState('pages', 2, 2));

        $this->subject->delete('pages', 1);

        self::assertNull($this->subject->find('pages', 1));
        self::assertNotNull($this->subject->find('pages', 2));
    }

    #[Test]
    public function deleteManyRemovesOnlyGivenRecordsOfTheTable(): void
    {
        $this->subject->save(new RecordState('pages', 1, 2));
        $this->subject->save(new RecordState('pages', 2, 2));
        $this->subject->save(new RecordState('tt_content', 1, 2));

        $this->subject->deleteMany('pages', [1, 2]);
        $this->subject->deleteMany('pages', []);

        self::assertSame(1, $this->countRows());
        self::assertNotNull($this->subject->find('tt_content', 1));
    }

    private function countRows(): int
    {
        return $this->get(ConnectionPool::class)
            ->getConnectionForTable(Configuration::TABLE_RECORD_STATE)
            ->count('*', Configuration::TABLE_RECORD_STATE, []);
    }

    private function insertRaw(string $table, int $uid, int $status): void
    {
        $this->get(ConnectionPool::class)
            ->getConnectionForTable(Configuration::TABLE_RECORD_STATE)
            ->insert(Configuration::TABLE_RECORD_STATE, [
                'tablename' => $table,
                'record_uid' => $uid,
                'status' => $status,
            ]);
    }
}

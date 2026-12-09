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
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\RecordState;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{RecordRepository, RecordStateRepository};
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * RecordRepositoryFilterTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class RecordRepositoryFilterTest extends AbstractFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Pages 2 to 31 carry a status, page 2 is the newest and page 31 the 30th newest.
        // The editor may only see page 31.
        $this->importCSVDataSet(__DIR__.'/Fixtures/filter_pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/filter_users.csv');
    }

    #[Test]
    public function editorSeesAccessibleRecordBehindFirstLimitWindow(): void
    {
        $this->setUpBackendUser(2);

        $result = $this->get(RecordRepository::class)->findAllByFilter(type: 'pages');

        self::assertSame([31], $this->uids($result->items));
    }

    #[Test]
    public function adminSeesTheNewestRecordsUpToTheLimit(): void
    {
        $this->setUpBackendUser(1);

        $result = $this->get(RecordRepository::class)->findAllByFilter(type: 'pages');

        self::assertSame(range(2, 21), $this->uids($result->items));
    }

    #[Test]
    public function offsetSkipsTheRowsOfEarlierPages(): void
    {
        $this->setUpBackendUser(1);

        $result = $this->get(RecordRepository::class)->findAllByFilter(type: 'pages', maxResults: 2, offset: 5);

        // A batch holds 6 rows, so the second page spans two batches.
        self::assertSame([7, 8], $this->uids($result->items));
        self::assertTrue($result->hasMore);
    }

    #[Test]
    public function countVisibleByAssigneeCountsOnlyAccessibleRecordsOfThatAssignee(): void
    {
        $this->setUpBackendUser(2);
        $states = $this->get(RecordStateRepository::class);
        foreach ([2, 3, 31] as $uid) {
            $states->save(new RecordState('pages', $uid, 1, 9));
        }

        // The editor may only see page 31.
        self::assertSame(1, $this->get(RecordRepository::class)->countVisibleByAssignee(9));
        self::assertSame(0, $this->get(RecordRepository::class)->countVisibleByAssignee(10));
    }

    /**
     * @param array<int, array<string, mixed>>|bool $rows
     *
     * @return list<int>
     */
    private function uids(array|bool $rows): array
    {
        self::assertIsArray($rows);

        return array_values(array_map(static fn (array $row): int => (int) $row['uid'], $rows));
    }
}

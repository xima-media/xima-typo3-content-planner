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

use Doctrine\DBAL\Platforms\SQLitePlatform;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\RecordRepository;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * RecordRepositoryFilterTest.
 *
 * findAllByFilter() builds parenthesised UNION SQL that SQLite rejects, so these cases
 * only run against MySQL/MariaDB (typo3DatabaseDriver=mysqli or pdo_mysql).
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class RecordRepositoryFilterTest extends AbstractFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->get(ConnectionPool::class)->getConnectionForTable('pages')->getDatabasePlatform() instanceof SQLitePlatform) {
            self::markTestSkipped('findAllByFilter() UNION SQL is not supported by SQLite.');
        }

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

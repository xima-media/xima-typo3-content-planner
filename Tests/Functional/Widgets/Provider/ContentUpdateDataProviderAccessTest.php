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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Widgets\Provider;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\HistoryItem;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;
use Xima\XimaTypo3ContentPlanner\Widgets\Provider\ContentUpdateDataProvider;

/**
 * ContentUpdateDataProviderAccessTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class ContentUpdateDataProviderAccessTest extends AbstractFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['registerAdditionalRecordTables'] ??= [];
        $this->importCSVDataSet(__DIR__.'/../../Repository/Fixtures/filter_pages.csv');
        $this->importCSVDataSet(__DIR__.'/../../Repository/Fixtures/filter_users.csv');

        // Page 2 has the newest history row, page 31 the 30th newest. The editor may only see page 31.
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('sys_history');
        for ($uid = 2; $uid <= 31; ++$uid) {
            $connection->insert('sys_history', [
                'tstamp' => 200000 - $uid,
                'actiontype' => 1,
                'usertype' => 'BE',
                'userid' => 1,
                'recuid' => $uid,
                'tablename' => 'pages',
                'history_data' => '{"oldRecord":{"tx_ximatypo3contentplanner_status":"0"},"newRecord":{"tx_ximatypo3contentplanner_status":"1"}}',
                'workspace' => 0,
                'correlation_id' => '',
            ]);
        }
    }

    #[Test]
    public function editorSeesAccessibleHistoryRowBehindTheDisplayLimit(): void
    {
        $this->loginAs(2);

        $items = (new ContentUpdateDataProvider($this->get(ConnectionPool::class), $this->get(Context::class)))->fetchUpdateData(maxItems: 15);

        self::assertSame([31], $this->recordUids($items));
    }

    #[Test]
    public function editorSeesAccessibleHistoryRowInASecondBatch(): void
    {
        // 100 newer rows of a page the editor may not see fill the whole first batch.
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('sys_history');
        for ($i = 0; $i < 100; ++$i) {
            $connection->insert('sys_history', [
                'tstamp' => 300000 + $i,
                'actiontype' => 1,
                'usertype' => 'BE',
                'userid' => 1,
                'recuid' => 2,
                'tablename' => 'pages',
                'history_data' => '{"oldRecord":{"tx_ximatypo3contentplanner_status":"0"},"newRecord":{"tx_ximatypo3contentplanner_status":"1"}}',
                'workspace' => 0,
                'correlation_id' => '',
            ]);
        }
        $this->loginAs(2);

        $items = (new ContentUpdateDataProvider($this->get(ConnectionPool::class), $this->get(Context::class)))->fetchUpdateData(maxItems: 15);

        self::assertSame([31], $this->recordUids($items));
    }

    #[Test]
    public function getItemsFindsAccessibleRowInASecondBatchInsideTheWindow(): void
    {
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('sys_history');
        $connection->executeStatement('UPDATE sys_history SET tstamp = tstamp + ?', [time() - 400000]);
        for ($i = 0; $i < 100; ++$i) {
            $connection->insert('sys_history', [
                'tstamp' => time() - 1000 + $i,
                'actiontype' => 1,
                'usertype' => 'BE',
                'userid' => 1,
                'recuid' => 2,
                'tablename' => 'pages',
                'history_data' => '{"oldRecord":{"tx_ximatypo3contentplanner_status":"0"},"newRecord":{"tx_ximatypo3contentplanner_status":"1"}}',
                'workspace' => 0,
                'correlation_id' => '',
            ]);
        }
        $this->loginAs(2);

        $items = (new ContentUpdateDataProvider($this->get(ConnectionPool::class), $this->get(Context::class)))->getItems();

        self::assertSame([31], $this->recordUids($items));
    }

    #[Test]
    public function adminSeesTheNewestHistoryRowsUpToTheLimit(): void
    {
        $this->loginAs(1);

        $items = (new ContentUpdateDataProvider($this->get(ConnectionPool::class), $this->get(Context::class)))->fetchUpdateData(maxItems: 15);

        self::assertSame(range(2, 16), $this->recordUids($items));
    }

    private function loginAs(int $userUid): void
    {
        $backendUser = $this->setUpBackendUser($userUid);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);
    }

    /**
     * @param HistoryItem[] $items
     *
     * @return list<int>
     */
    private function recordUids(array $items): array
    {
        return array_values(array_map(static fn (HistoryItem $item): int => (int) $item->data['recuid'], $items));
    }
}

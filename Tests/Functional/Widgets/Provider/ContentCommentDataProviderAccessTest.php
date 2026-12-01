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
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\CommentItem;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;
use Xima\XimaTypo3ContentPlanner\Widgets\Provider\ContentCommentDataProvider;

/**
 * ContentCommentDataProviderAccessTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class ContentCommentDataProviderAccessTest extends AbstractFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__.'/../../Repository/Fixtures/filter_pages.csv');
        $this->importCSVDataSet(__DIR__.'/../../Repository/Fixtures/filter_users.csv');

        // The comment on page 2 is the newest, the one on page 31 the 30th newest. The editor may only see page 31.
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable(Configuration::TABLE_COMMENT);
        for ($uid = 2; $uid <= 31; ++$uid) {
            $connection->insert(Configuration::TABLE_COMMENT, [
                'pid' => 0,
                'foreign_uid' => $uid,
                'foreign_table' => 'pages',
                'content' => 'Comment '.$uid,
                'author' => 1,
                'crdate' => 200000 - $uid,
            ]);
        }
    }

    #[Test]
    public function editorSeesAccessibleCommentBehindTheDisplayLimit(): void
    {
        $this->loginAs(2);

        $items = (new ContentCommentDataProvider($this->get(ConnectionPool::class)))->getItems();

        self::assertSame([31], $this->foreignUids($items));
    }

    #[Test]
    public function editorSeesAccessibleCommentInASecondBatch(): void
    {
        // 100 newer comments on a page the editor may not see fill the whole first batch.
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable(Configuration::TABLE_COMMENT);
        for ($i = 0; $i < 100; ++$i) {
            $connection->insert(Configuration::TABLE_COMMENT, [
                'pid' => 0,
                'foreign_uid' => 2,
                'foreign_table' => 'pages',
                'content' => 'Newer '.$i,
                'author' => 1,
                'crdate' => 300000 + $i,
            ]);
        }
        $this->loginAs(2);

        $items = (new ContentCommentDataProvider($this->get(ConnectionPool::class)))->getItems();

        self::assertSame([31], $this->foreignUids($items));
    }

    #[Test]
    public function adminSeesTheNewestCommentsUpToTheLimit(): void
    {
        $this->loginAs(1);

        $items = (new ContentCommentDataProvider($this->get(ConnectionPool::class)))->getItems();

        self::assertSame(range(2, 11), $this->foreignUids($items));
    }

    #[Test]
    public function commentOfDeletedRecordIsSkipped(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable(Configuration::TABLE_COMMENT)->insert(Configuration::TABLE_COMMENT, [
            'pid' => 0,
            'foreign_uid' => 999,
            'foreign_table' => 'pages',
            'content' => 'Orphan',
            'author' => 1,
            'crdate' => 1,
        ]);
        $this->loginAs(1);

        $items = (new ContentCommentDataProvider($this->get(ConnectionPool::class)))->getItems();

        self::assertSame(range(2, 11), $this->foreignUids($items));
    }

    private function loginAs(int $userUid): void
    {
        $backendUser = $this->setUpBackendUser($userUid);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);
    }

    /**
     * @param CommentItem[] $items
     *
     * @return list<int>
     */
    private function foreignUids(array $items): array
    {
        return array_values(array_map(static fn (CommentItem $item): int => (int) $item->data['foreign_uid'], $items));
    }
}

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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Hooks;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * Runs deletes through the real DataHandler, so the hooks are exercised in the order and
 * with the permission checks the core applies.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class DataHandlerHookDeleteTest extends AbstractFunctionalTestCase
{
    private const ADMIN = 1;
    private const COMMENTER = 3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__.'/Fixtures/delete_be_users.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/delete_pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/delete_comments.csv');
    }

    #[Test]
    public function nonAuthorWithoutPermissionCannotDeleteAComment(): void
    {
        $this->loginBackendUser(self::COMMENTER);

        $dataHandler = $this->delete(Configuration::TABLE_COMMENT, 1);

        self::assertFalse($this->isDeleted(Configuration::TABLE_COMMENT, 1), 'a foreign comment must survive the delete');
        self::assertFalse($this->isDeleted(Configuration::TABLE_COMMENT, 2), 'its replies must survive as well');
        self::assertNotSame([], $dataHandler->errorLog, 'the denied delete must be reported');
    }

    #[Test]
    public function authorDeletesOwnCommentAndItsReplies(): void
    {
        $this->loginBackendUser(self::COMMENTER);

        $dataHandler = $this->delete(Configuration::TABLE_COMMENT, 4);

        self::assertSame([], $dataHandler->errorLog);
        self::assertTrue($this->isDeleted(Configuration::TABLE_COMMENT, 4));
        self::assertTrue($this->isDeleted(Configuration::TABLE_COMMENT, 5), 'replies must follow their root comment');
        self::assertFalse($this->isDeleted(Configuration::TABLE_COMMENT, 1), 'other threads stay untouched');
    }

    #[Test]
    public function recordDeleteCascadesToForeignCommentsWithoutReportingAnError(): void
    {
        $this->loginBackendUser(self::COMMENTER);

        // Comment 8 is not stored on the page, so the core reaches it through the inline
        // relation and calls deleteAction() for it, which must not count as a comment delete.
        $dataHandler = $this->delete('pages', 10);

        self::assertSame([], $dataHandler->errorLog);
        self::assertTrue($this->isDeleted('pages', 10));
        self::assertTrue($this->isDeleted(Configuration::TABLE_COMMENT, 8));
    }

    #[Test]
    public function deniedRecordDeleteKeepsCommentsAndCounter(): void
    {
        $this->loginBackendUser(self::COMMENTER);

        $dataHandler = $this->delete('pages', 11);

        self::assertNotSame([], $dataHandler->errorLog, 'the fixture must make the core refuse this delete');
        self::assertFalse($this->isDeleted('pages', 11));
        self::assertFalse($this->isDeleted(Configuration::TABLE_COMMENT, 6));
        self::assertFalse($this->isDeleted(Configuration::TABLE_COMMENT, 7));
        self::assertSame(2, $this->commentCounterOfPage(11));
    }

    #[Test]
    public function allowedRecordDeleteRemovesCommentsAndResetsCounter(): void
    {
        $this->loginBackendUser(self::ADMIN);

        $this->delete('pages', 10);

        self::assertTrue($this->isDeleted('pages', 10));
        foreach ([1, 2, 4, 5, 8] as $commentUid) {
            self::assertTrue($this->isDeleted(Configuration::TABLE_COMMENT, $commentUid), 'comment '.$commentUid.' must be deleted');
        }
        self::assertSame(0, $this->commentCounterOfPage(10));
        self::assertFalse($this->isDeleted(Configuration::TABLE_COMMENT, 6), 'comments of other records stay untouched');
    }

    #[Test]
    public function recordDeleteInAWorkspaceKeepsLiveComments(): void
    {
        $backendUser = $this->loginBackendUser(self::ADMIN);
        $backendUser->workspace = 1;

        $dataHandler = $this->delete('pages', 10);

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame(1, $this->getConnectionPool()->getConnectionForTable('pages')->count('uid', 'pages', ['t3ver_wsid' => 1, 't3ver_oid' => 10]), 'the delete must have created a workspace placeholder');
        self::assertFalse($this->isDeleted('pages', 10), 'the live page must stay until the workspace is published');
        foreach ([1, 2, 4, 5] as $commentUid) {
            self::assertFalse($this->isDeleted(Configuration::TABLE_COMMENT, $commentUid), 'comment '.$commentUid.' must stay');
        }
        self::assertSame(4, $this->commentCounterOfPage(10));
    }

    private function delete(string $table, int $uid): DataHandler
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], [$table => [$uid => ['delete' => 1]]]);
        $dataHandler->process_cmdmap();

        return $dataHandler;
    }

    private function isDeleted(string $table, int $uid): bool
    {
        return 1 === (int) $this->rawRow($table, $uid)['deleted'];
    }

    private function commentCounterOfPage(int $uid): int
    {
        return (int) $this->rawRow('pages', $uid)[Configuration::FIELD_COMMENTS];
    }

    /**
     * Reads past the default restrictions, which would hide exactly the deleted rows under test.
     *
     * @return array<string, mixed>
     */
    private function rawRow(string $table, int $uid): array
    {
        $queryBuilder = $this->getConnectionPool()->getQueryBuilderForTable($table);
        $queryBuilder->getRestrictions()->removeAll();
        $row = $queryBuilder->select('*')
            ->from($table)
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchAssociative();
        self::assertIsArray($row, $table.':'.$uid.' must exist');

        return $row;
    }
}

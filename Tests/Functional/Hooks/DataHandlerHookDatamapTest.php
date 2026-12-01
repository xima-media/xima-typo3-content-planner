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

use PHPUnit\Framework\Attributes\{DataProvider, Test};
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * Saves comments through the real DataHandler and checks the stored row. Every case runs
 * with the comment table first and second in the datamap, since the core hands the hooks
 * a copy of each record's fields and only evaluates what they return.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class DataHandlerHookDatamapTest extends AbstractFunctionalTestCase
{
    private const ADMIN = 1;
    private const COMMENTER = 3;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__.'/Fixtures/datamap_be_users.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/datamap_pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/datamap_comments.csv');
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function datamapOrders(): array
    {
        return [
            'comment table first' => [false],
            'comment table second' => [true],
        ];
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function todoCountersAreStored(bool $pageFirst): void
    {
        $this->loginBackendUser(self::ADMIN);

        $this->save($pageFirst, [1 => ['content' => '<input type="checkbox" checked><input type="checkbox">']]);

        $comment = $this->comment(1);
        self::assertSame(2, (int) $comment['todo_total']);
        self::assertSame(1, (int) $comment['todo_resolved']);
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function resolvingWithoutPermissionIsDropped(bool $pageFirst): void
    {
        $this->loginBackendUser(self::COMMENTER);

        $this->save($pageFirst, [1 => ['resolved_date' => 999, 'resolved_user' => self::COMMENTER]]);

        $comment = $this->comment(1);
        self::assertSame(0, (int) $comment['resolved_date']);
        self::assertSame(0, (int) $comment['resolved_user']);
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function resolvingWithPermissionStoresServerSideValues(bool $pageFirst): void
    {
        $this->loginBackendUser(self::ADMIN);
        $before = time();

        $this->save($pageFirst, [1 => ['resolved_date' => 999, 'resolved_user' => 2]]);

        $comment = $this->comment(1);
        self::assertSame(self::ADMIN, (int) $comment['resolved_user']);
        self::assertGreaterThanOrEqual($before, (int) $comment['resolved_date']);
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function editingAForeignCommentWithoutPermissionIsDropped(bool $pageFirst): void
    {
        $this->loginBackendUser(self::COMMENTER);

        $this->save($pageFirst, [1 => ['content' => 'Hijacked <input type="checkbox"><input type="checkbox">']]);

        $comment = $this->comment(1);
        self::assertSame('Root comment', $comment['content']);
        self::assertSame(0, (int) $comment['edited']);
        self::assertSame(0, (int) $comment['todo_total'], 'to-dos of rejected content must not be counted');
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function editingWithPermissionMarksTheCommentAsEdited(bool $pageFirst): void
    {
        $this->loginBackendUser(self::ADMIN);

        $this->save($pageFirst, [1 => ['content' => 'Edited content']]);

        $comment = $this->comment(1);
        self::assertSame('Edited content', $comment['content']);
        self::assertSame(1, (int) $comment['edited']);
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function newCommentWithoutAuthorGetsTheCurrentUser(bool $pageFirst): void
    {
        $this->loginBackendUser(self::ADMIN);

        $dataHandler = $this->save($pageFirst, ['NEW1' => $this->newComment([])]);

        self::assertSame(self::ADMIN, (int) $this->comment((int) $dataHandler->substNEWwithIDs['NEW1'])['author']);
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function newCommentKeepsAProgrammaticAuthor(bool $pageFirst): void
    {
        $this->loginBackendUser(self::ADMIN);

        $dataHandler = $this->save($pageFirst, ['NEW1' => $this->newComment(['author' => 2])]);

        self::assertSame(2, (int) $this->comment((int) $dataHandler->substNEWwithIDs['NEW1'])['author']);
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function newCommentOfANonAdminIgnoresAForeignAuthor(bool $pageFirst): void
    {
        $this->loginBackendUser(self::COMMENTER);

        $dataHandler = $this->save($pageFirst, ['NEW1' => $this->newComment(['author' => self::ADMIN])]);

        self::assertSame(self::COMMENTER, (int) $this->comment((int) $dataHandler->substNEWwithIDs['NEW1'])['author']);
    }

    #[Test]
    public function newCommentFollowsTheUserOfTheDataHandlerNotTheGlobalOne(): void
    {
        // The DataHandler authorises the write for the user passed to start(), here a non-admin,
        // while the global backend user is an admin.
        $commenter = $this->loginBackendUser(self::COMMENTER);
        $this->setUpBackendUser(self::ADMIN);

        $dataHandler = $this->save(true, ['NEW1' => $this->newComment(['author' => 2])], $commenter);

        self::assertSame(self::COMMENTER, (int) $this->comment((int) $dataHandler->substNEWwithIDs['NEW1'])['author']);
    }

    #[Test]
    public function newCommentOfAnAdminDataHandlerUserKeepsItsAuthorWhileTheGlobalUserIsNoAdmin(): void
    {
        $admin = $this->loginBackendUser(self::ADMIN);
        $this->setUpBackendUser(self::COMMENTER);

        $dataHandler = $this->save(true, ['NEW1' => $this->newComment(['author' => 2])], $admin);

        self::assertSame(2, (int) $this->comment((int) $dataHandler->substNEWwithIDs['NEW1'])['author']);
    }

    #[Test]
    #[DataProvider('usersAndDatamapOrders')]
    public function replyToACommentOfAnotherRecordBecomesARootComment(int $user, bool $pageFirst): void
    {
        $this->loginBackendUser($user);

        $dataHandler = $this->save($pageFirst, ['NEW1' => $this->newComment(['author' => $user, 'parent_uid' => 4])]);

        self::assertSame(0, (int) $this->comment((int) $dataHandler->substNEWwithIDs['NEW1'])['parent_uid']);
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function usersAndDatamapOrders(): array
    {
        return [
            'commenter, comment table first' => [self::COMMENTER, false],
            'commenter, comment table second' => [self::COMMENTER, true],
            'admin, comment table first' => [self::ADMIN, false],
            'admin, comment table second' => [self::ADMIN, true],
        ];
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function replyToAReplyIsAttachedToTheRootComment(bool $pageFirst): void
    {
        $this->loginBackendUser(self::ADMIN);

        $dataHandler = $this->save($pageFirst, ['NEW1' => $this->newComment(['parent_uid' => 2])]);

        self::assertSame(1, (int) $this->comment((int) $dataHandler->substNEWwithIDs['NEW1'])['parent_uid']);
    }

    /**
     * @return array<string, array{int, int, bool}>
     */
    public static function usersCommentsAndDatamapOrders(): array
    {
        return [
            'foreign comment, comment table first' => [self::COMMENTER, 1, false],
            'foreign comment, comment table second' => [self::COMMENTER, 1, true],
            'own comment, comment table first' => [self::COMMENTER, 3, false],
            'own comment, comment table second' => [self::COMMENTER, 3, true],
            'admin, comment table first' => [self::ADMIN, 1, false],
            'admin, comment table second' => [self::ADMIN, 1, true],
        ];
    }

    #[Test]
    #[DataProvider('usersCommentsAndDatamapOrders')]
    public function originOfAnExistingCommentCannotBeChanged(int $user, int $uid, bool $pageFirst): void
    {
        $this->loginBackendUser($user);
        $before = $this->comment($uid);

        $this->save($pageFirst, [$uid => [
            'author' => 2,
            'foreign_table' => 'tt_content',
            'foreign_uid' => 99,
            'parent_uid' => 2,
        ]]);

        $comment = $this->comment($uid);
        self::assertSame((int) $before['author'], (int) $comment['author']);
        self::assertSame('pages', $comment['foreign_table']);
        self::assertSame(10, (int) $comment['foreign_uid']);
        self::assertSame(0, (int) $comment['parent_uid']);
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function newCommentStoresItsOrigin(bool $pageFirst): void
    {
        $this->loginBackendUser(self::COMMENTER);

        $dataHandler = $this->save($pageFirst, ['NEW1' => $this->newComment(['author' => self::COMMENTER, 'parent_uid' => 1])]);

        $comment = $this->comment((int) $dataHandler->substNEWwithIDs['NEW1']);
        self::assertSame(self::COMMENTER, (int) $comment['author']);
        self::assertSame('pages', $comment['foreign_table']);
        self::assertSame(10, (int) $comment['foreign_uid']);
        self::assertSame(1, (int) $comment['parent_uid']);
    }

    /**
     * @param array<string|int, array<string, mixed>> $comments
     */
    private function save(bool $pageFirst, array $comments, ?BackendUserAuthentication $actingUser = null): DataHandler
    {
        $datamap = $pageFirst
            ? ['pages' => [10 => ['title' => 'Touched']], Configuration::TABLE_COMMENT => $comments]
            : [Configuration::TABLE_COMMENT => $comments, 'pages' => [10 => ['title' => 'Touched']]];

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($datamap, [], $actingUser);
        $dataHandler->process_datamap();

        return $dataHandler;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function newComment(array $fields): array
    {
        return [
            'pid' => 10,
            'foreign_table' => 'pages',
            'foreign_uid' => 10,
            'content' => 'A new comment',
            ...$fields,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function comment(int $uid): array
    {
        $row = $this->getConnectionPool()->getConnectionForTable(Configuration::TABLE_COMMENT)
            ->select(['*'], Configuration::TABLE_COMMENT, ['uid' => $uid])
            ->fetchAssociative();
        self::assertIsArray($row);

        return $row;
    }
}

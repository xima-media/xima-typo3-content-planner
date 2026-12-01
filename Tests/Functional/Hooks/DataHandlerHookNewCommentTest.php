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
use Xima\XimaTypo3ContentPlanner\Utility\{ExtensionUtility, PlannerUtility};

use function sprintf;

/**
 * A new comment is only stored for a user who may create comments and see the record it is
 * attached to. A denied comment leaves no row and no id behind, so the checks run with the
 * comment table first and second.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class DataHandlerHookNewCommentTest extends AbstractFunctionalTestCase
{
    private const ADMIN = 1;
    private const COMMENTER = 6;
    private const VIEWER_WITHOUT_COMMENT_CREATE = 5;
    private const SUBTREE_CREATOR = 8;
    private const CLI = 9;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__.'/Fixtures/newcomment_be_users.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/newcomment_pages.csv');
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
    public function commentWithoutCreatePermissionIsNotStored(bool $pageFirst): void
    {
        $this->loginBackendUser(self::VIEWER_WITHOUT_COMMENT_CREATE);

        $dataHandler = $this->save($pageFirst, $this->newComment(10));

        $this->assertDenied($dataHandler, 'pages:10');
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function commentOnARecordOutsideTheUsersAccessIsNotStored(bool $pageFirst): void
    {
        $this->loginBackendUser(self::COMMENTER);

        // The comment sits on a page the user may edit, only the record it is attached to is out of reach
        $dataHandler = $this->save($pageFirst, $this->newComment(20));

        $this->assertDenied($dataHandler, 'pages:20');
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function commentOnAnAccessibleRecordIsStored(bool $pageFirst): void
    {
        $this->loginBackendUser(self::COMMENTER);

        $dataHandler = $this->save($pageFirst, $this->newComment(10));

        $comment = $this->comment((int) $dataHandler->substNEWwithIDs['NEW1']);
        self::assertSame('pages', $comment['foreign_table']);
        self::assertSame(10, (int) $comment['foreign_uid']);
        self::assertSame([], $dataHandler->errorLog);
    }

    #[Test]
    #[DataProvider('usersAndDatamapOrders')]
    public function commentOnAnUnregisteredTableIsNotStored(int $user, bool $pageFirst): void
    {
        $this->loginBackendUser($user);

        $dataHandler = $this->save($pageFirst, $this->newComment(5, ['foreign_table' => 'be_users']));

        $this->assertDenied($dataHandler, 'be_users:5');
    }

    #[Test]
    #[DataProvider('usersAndDatamapOrders')]
    public function commentOnANonExistingRecordIsNotStored(int $user, bool $pageFirst): void
    {
        $this->loginBackendUser($user);

        $dataHandler = $this->save($pageFirst, $this->newComment(99));

        $this->assertDenied($dataHandler, 'pages:99');
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function commentWithATableButNoRecordIsNotStored(bool $pageFirst): void
    {
        $this->loginBackendUser(self::COMMENTER);

        $dataHandler = $this->save($pageFirst, $this->newComment(0));

        $this->assertDenied($dataHandler, 'pages:0');
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function adminMayCommentOnARecordOutsideAnyMount(bool $pageFirst): void
    {
        $this->loginBackendUser(self::ADMIN);

        $dataHandler = $this->save($pageFirst, $this->newComment(20, ['author' => 2]));

        $comment = $this->comment((int) $dataHandler->substNEWwithIDs['NEW1']);
        self::assertSame(20, (int) $comment['foreign_uid']);
        self::assertSame(2, (int) $comment['author']);
        self::assertSame([], $dataHandler->errorLog);
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function cliUserMayCommentOnARecordOutsideAnyMount(bool $pageFirst): void
    {
        $this->loginBackendUser(self::CLI);

        $dataHandler = $this->save($pageFirst, $this->newComment(20));

        self::assertSame(20, (int) $this->comment((int) $dataHandler->substNEWwithIDs['NEW1'])['foreign_uid']);
        self::assertSame([], $dataHandler->errorLog);
    }

    #[Test]
    public function permissionsAreJudgedForTheUserOfTheDataHandlerNotTheGlobalOne(): void
    {
        // The DataHandler writes for a user without comment-create, while the global user is an admin
        $viewer = $this->loginBackendUser(self::VIEWER_WITHOUT_COMMENT_CREATE);
        $admin = $this->setUpBackendUser(self::ADMIN);

        $dataHandler = $this->save(true, $this->newComment(10), $viewer);

        $this->assertDenied($dataHandler, 'pages:10');
        self::assertSame($admin, $GLOBALS['BE_USER'], 'the global user must be restored');
    }

    #[Test]
    public function aCommentOfAnAdminDataHandlerUserIsStoredWhileTheGlobalUserIsNoAdmin(): void
    {
        $admin = $this->loginBackendUser(self::ADMIN);
        $viewer = $this->setUpBackendUser(self::VIEWER_WITHOUT_COMMENT_CREATE);

        $dataHandler = $this->save(true, $this->newComment(20), $admin);

        self::assertSame(20, (int) $this->comment((int) $dataHandler->substNEWwithIDs['NEW1'])['foreign_uid']);
        self::assertSame($viewer, $GLOBALS['BE_USER'], 'the global user must be restored');
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function aDeniedCommentReferencedByARecordLeavesNoReferenceBehind(bool $pageFirst): void
    {
        $this->loginBackendUser(self::VIEWER_WITHOUT_COMMENT_CREATE);

        $dataHandler = $this->saveRaw($this->inlineDatamap($pageFirst));

        self::assertSame(0, $this->commentCount());
        self::assertArrayNotHasKey('NEW1', $dataHandler->substNEWwithIDs);
        self::assertSame(0, (int) $this->page(10)[Configuration::FIELD_COMMENTS]);
        self::assertCount(1, $dataHandler->errorLog);
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function inlineCommentWithoutATargetIsAttachedForAUserWithPermission(bool $pageFirst): void
    {
        $this->loginBackendUser(self::COMMENTER);

        $dataHandler = $this->saveRaw($this->inlineDatamap($pageFirst));

        $comment = $this->comment((int) $dataHandler->substNEWwithIDs['NEW1']);
        self::assertSame('pages', $comment['foreign_table']);
        self::assertSame(10, (int) $comment['foreign_uid']);
        self::assertSame(1, (int) $this->page(10)[Configuration::FIELD_COMMENTS]);
    }

    #[Test]
    public function addCommentsToRecordStillWorks(): void
    {
        $this->loginBackendUser(self::ADMIN);

        PlannerUtility::addCommentsToRecord('pages', 20, 'Programmatic comment', 2);

        self::assertSame(1, $this->commentCount());
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function creatorMayNotCommentOnARootPageOutsideTheMounts(bool $pageFirst): void
    {
        $this->loginBackendUser(self::COMMENTER);

        // Page 2 has pid 0 like a folder row, but it is a page and needs the page access check
        $dataHandler = $this->save($pageFirst, $this->newComment(2));

        $this->assertDenied($dataHandler, 'pages:2');
    }

    #[Test]
    #[DataProvider('datamapOrders')]
    public function creatorMayCommentOnTheRootOfTheirMount(bool $pageFirst): void
    {
        // The mount is page 10, its parent page 1 is outside the mount and not readable
        $this->loginBackendUser(self::SUBTREE_CREATOR);

        $dataHandler = $this->save($pageFirst, $this->newComment(10));

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame(1, $this->commentCount());
    }

    #[Test]
    public function creatorMayCommentOnAMountedSiteRoot(): void
    {
        // Page 1 has pid 0 and is the mount of this user
        $this->loginBackendUser(self::COMMENTER);

        $dataHandler = $this->save(false, $this->newComment(1));

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame(1, $this->commentCount());
    }

    #[Test]
    public function creatorMayCommentOnAFolder(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['enableFilelistSupport'] = 1;
        $this->importCSVDataSet(__DIR__.'/Fixtures/newcomment_folder.csv');
        self::assertTrue(ExtensionUtility::isRegisteredRecordTable(Configuration::TABLE_FOLDER), 'folders must be registered');
        $this->loginBackendUser(7);

        $dataHandler = $this->saveRaw([Configuration::TABLE_COMMENT => ['NEW1' => $this->newComment(1, ['foreign_table' => Configuration::TABLE_FOLDER])]]);

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame(1, $this->commentCount());
    }

    #[Test]
    public function adminMayCommentOnAFolder(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['enableFilelistSupport'] = 1;
        $this->importCSVDataSet(__DIR__.'/Fixtures/newcomment_folder.csv');
        $this->loginBackendUser(self::ADMIN);

        $dataHandler = $this->saveRaw([Configuration::TABLE_COMMENT => ['NEW1' => $this->newComment(1, ['foreign_table' => Configuration::TABLE_FOLDER])]]);

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame(1, $this->commentCount());
    }

    private function assertDenied(DataHandler $dataHandler, string $target): void
    {
        self::assertSame(0, $this->commentCount(), 'no comment row may be stored');
        self::assertArrayNotHasKey('NEW1', $dataHandler->substNEWwithIDs);
        self::assertCount(1, $dataHandler->errorLog);
        self::assertStringContainsString(sprintf('Attempt to create comment on "%s" without permission', $target), $dataHandler->errorLog[0]);
    }

    /**
     * @return array<string, array<string|int, array<string, mixed>>>
     */
    private function inlineDatamap(bool $pageFirst): array
    {
        $page = ['pages' => [10 => [Configuration::FIELD_COMMENTS => 'NEW1']]];
        $comment = [Configuration::TABLE_COMMENT => ['NEW1' => ['pid' => 10, 'content' => 'Added inline']]];

        return $pageFirst ? [...$page, ...$comment] : [...$comment, ...$page];
    }

    /**
     * @param array<string, mixed> $comment
     */
    private function save(bool $pageFirst, array $comment, ?BackendUserAuthentication $actingUser = null): DataHandler
    {
        $page = ['pages' => [10 => ['title' => 'Touched']]];
        $comments = [Configuration::TABLE_COMMENT => ['NEW1' => $comment]];

        return $this->saveRaw($pageFirst ? [...$page, ...$comments] : [...$comments, ...$page], $actingUser);
    }

    /**
     * @param array<string, array<string|int, array<string, mixed>>> $datamap
     */
    private function saveRaw(array $datamap, ?BackendUserAuthentication $actingUser = null): DataHandler
    {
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
    private function newComment(int $foreignUid, array $fields = []): array
    {
        return [
            'pid' => 10,
            'foreign_table' => 'pages',
            'foreign_uid' => $foreignUid,
            'content' => 'A new comment',
            ...$fields,
        ];
    }

    private function commentCount(): int
    {
        return $this->getConnectionPool()->getConnectionForTable(Configuration::TABLE_COMMENT)
            ->count('*', Configuration::TABLE_COMMENT, []);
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

    /**
     * @return array<string, mixed>
     */
    private function page(int $uid): array
    {
        $row = $this->getConnectionPool()->getConnectionForTable('pages')
            ->select(['*'], 'pages', ['uid' => $uid])
            ->fetchAssociative();
        self::assertIsArray($row);

        return $row;
    }
}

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

namespace Xima\XimaTypo3ContentPlanner\Tests\Unit\Utility\Security;

use Doctrine\DBAL\Result;
use PHPUnit\Framework\TestCase;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\Expression\ExpressionBuilder;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

/**
 * PermissionUtilityTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class PermissionUtilityTest extends TestCase
{
    protected function setUp(): void
    {
        // Reset BE_USER global for each test
        $GLOBALS['BE_USER'] = $this->createMockBackendUser();
    }

    protected function tearDown(): void
    {
        PermissionUtility::resetCache();
        GeneralUtility::purgeInstances();
        unset($GLOBALS['BE_USER']);
    }

    // ==================== isOwnComment Tests ====================

    public function testIsOwnCommentReturnsTrueForOwnComment(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5]);

        $comment = ['author' => 5];

        self::assertTrue(PermissionUtility::isOwnComment($comment));
    }

    public function testIsOwnCommentReturnsFalseForForeignComment(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5]);

        $comment = ['author' => 10];

        self::assertFalse(PermissionUtility::isOwnComment($comment));
    }

    public function testIsOwnCommentReturnsFalseWhenNoAuthorSet(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5]);

        $comment = [];

        self::assertFalse(PermissionUtility::isOwnComment($comment));
    }

    public function testIsOwnCommentReturnsFalseWhenUserIdIsZero(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 0]);

        $comment = ['author' => 0];

        self::assertFalse(PermissionUtility::isOwnComment($comment));
    }

    // ==================== Admin Bypass Tests ====================

    public function testAdminHasFullAccess(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(true);

        self::assertTrue(PermissionUtility::canChangeStatus());
        self::assertTrue(PermissionUtility::canUnsetStatus());
        self::assertTrue(PermissionUtility::canResolveComment());
        self::assertTrue(PermissionUtility::canAssignSelf());
        self::assertTrue(PermissionUtility::canAssignOthers());
        self::assertTrue(PermissionUtility::isStatusAllowedForUser(1));
        self::assertTrue(PermissionUtility::isTableAllowedForUser('pages'));
    }

    // ==================== checkContentStatusVisibility Tests ====================

    public function testCheckContentStatusVisibilityReturnsFalseWhenHidden(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(true, [
            'tx_ximatypo3contentplanner_hide' => 1,
        ]);

        self::assertFalse(PermissionUtility::checkContentStatusVisibility());
    }

    public function testCheckContentStatusVisibilityReturnsTrueForAdminNotHidden(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(true, [
            'tx_ximatypo3contentplanner_hide' => 0,
        ]);

        self::assertTrue(PermissionUtility::checkContentStatusVisibility());
    }

    public function testCheckContentStatusVisibilityReturnsFalseWithoutPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], []);

        self::assertFalse(PermissionUtility::checkContentStatusVisibility());
    }

    public function testCheckContentStatusVisibilityReturnsTrueWithPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:content-status' => true,
        ]);

        self::assertTrue(PermissionUtility::checkContentStatusVisibility());
    }

    // ==================== hasFullAccess Tests ====================

    public function testHasFullAccessReturnsTrueWithPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:full-access' => true,
        ]);

        self::assertTrue(PermissionUtility::hasFullAccess());
    }

    public function testHasFullAccessReturnsFalseWithoutPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], []);

        self::assertFalse(PermissionUtility::hasFullAccess());
    }

    // ==================== Full Access Tests ====================

    public function testFullAccessPermissionGrantsAllPermissions(): void
    {
        // User has content-status (now labeled "Full Access") -> full access to everything
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5], [
            'custom_options:tx_ximatypo3contentplanner:content-status' => true,
        ]);

        self::assertTrue(PermissionUtility::hasFullAccess());
        self::assertTrue(PermissionUtility::canChangeStatus());
        self::assertTrue(PermissionUtility::canUnsetStatus());
        self::assertTrue(PermissionUtility::canResolveComment());
        self::assertTrue(PermissionUtility::canEditComment(['author' => 5]));
        self::assertTrue(PermissionUtility::canEditComment(['author' => 10]));
        self::assertTrue(PermissionUtility::canDeleteComment(['author' => 5]));
    }

    public function testViewOnlyPermissionGrantsVisibilityButNotActions(): void
    {
        // User has only view-only -> can see but no actions
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
        ]);

        self::assertTrue(PermissionUtility::checkContentStatusVisibility());
        self::assertFalse(PermissionUtility::hasFullAccess());
        self::assertFalse(PermissionUtility::canChangeStatus());
        self::assertFalse(PermissionUtility::canUnsetStatus());
    }

    public function testViewOnlyWithGranularPermissions(): void
    {
        // User has view-only AND a granular permission -> can see and perform specific action
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:status-change' => true,
        ]);

        self::assertTrue(PermissionUtility::checkContentStatusVisibility());
        self::assertFalse(PermissionUtility::hasFullAccess());
        self::assertTrue(PermissionUtility::canChangeStatus()); // Has this permission
        self::assertFalse(PermissionUtility::canUnsetStatus()); // Does NOT have this permission
    }

    // ==================== canEditComment Tests ====================

    public function testCanEditOwnCommentWithPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:comment-edit-own' => true,
        ]);

        $comment = ['author' => 5];

        self::assertTrue(PermissionUtility::canEditComment($comment));
    }

    public function testCanNotEditOwnCommentWithoutPermission(): void
    {
        // User has view-only and status-change, but NOT comment-edit-own
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:status-change' => true,
        ]);

        $comment = ['author' => 5];

        self::assertFalse(PermissionUtility::canEditComment($comment));
    }

    public function testCanEditForeignCommentWithPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:comment-edit-foreign' => true,
        ]);

        $comment = ['author' => 10];

        self::assertTrue(PermissionUtility::canEditComment($comment));
    }

    public function testCanNotEditForeignCommentWithoutPermission(): void
    {
        // User has view-only and comment-edit-own, but NOT comment-edit-foreign
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:comment-edit-own' => true,
        ]);

        $comment = ['author' => 10];

        self::assertFalse(PermissionUtility::canEditComment($comment));
    }

    // ==================== canDeleteComment Tests ====================

    public function testCanDeleteOwnCommentWithPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:comment-delete-own' => true,
        ]);

        $comment = ['author' => 5];

        self::assertTrue(PermissionUtility::canDeleteComment($comment));
    }

    public function testCanNotDeleteOwnCommentWithoutPermission(): void
    {
        // User has view-only and status-change, but NOT comment-delete-own
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:status-change' => true,
        ]);

        $comment = ['author' => 5];

        self::assertFalse(PermissionUtility::canDeleteComment($comment));
    }

    public function testCanDeleteForeignCommentWithPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 5], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:comment-delete-foreign' => true,
        ]);

        $comment = ['author' => 10];

        self::assertTrue(PermissionUtility::canDeleteComment($comment));
    }

    // ==================== canCreateComment Tests ====================

    public function testCanCreateCommentReturnsTrueForAdmin(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(true);

        self::assertTrue(PermissionUtility::canCreateComment());
    }

    public function testCanCreateCommentReturnsTrueWithFullAccess(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:content-status' => true,
            'tables_modify:tx_ximatypo3contentplanner_comment' => true,
        ]);

        self::assertTrue(PermissionUtility::canCreateComment());
    }

    public function testCanCreateCommentReturnsTrueWithPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:comment-create' => true,
            'tables_modify:tx_ximatypo3contentplanner_comment' => true,
        ]);

        self::assertTrue(PermissionUtility::canCreateComment());
    }

    public function testCanCreateCommentReturnsFalseWithoutPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'tables_modify:tx_ximatypo3contentplanner_comment' => true,
        ]);

        self::assertFalse(PermissionUtility::canCreateComment());
    }

    public function testCanCreateCommentReturnsFalseWithoutTablesModify(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:comment-create' => true,
        ]);

        self::assertFalse(PermissionUtility::canCreateComment());
    }

    // ==================== canAssignSelf Tests ====================

    public function testCanAssignSelfReturnsTrueWithAssignSelfPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:assign-self' => true,
        ]);

        self::assertTrue(PermissionUtility::canAssignSelf());
    }

    public function testCanAssignSelfReturnsTrueWithAssignOthersPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:assign-others' => true,
        ]);

        self::assertTrue(PermissionUtility::canAssignSelf());
    }

    public function testCanAssignSelfReturnsFalseWithoutAssignmentPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
        ]);

        self::assertFalse(PermissionUtility::canAssignSelf());
    }

    public function testCanAssignSelfReturnsFalseWithoutAnyPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], []);

        self::assertFalse(PermissionUtility::canAssignSelf());
    }

    // ==================== canAssignOthers Tests ====================

    public function testCanAssignOthersReturnsTrueWithPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:assign-others' => true,
        ]);

        self::assertTrue(PermissionUtility::canAssignOthers());
    }

    public function testCanAssignOthersReturnsFalseWithOnlyAssignSelf(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
            'custom_options:tx_ximatypo3contentplanner:assign-self' => true,
        ]);

        self::assertFalse(PermissionUtility::canAssignOthers());
    }

    public function testCanAssignOthersReturnsFalseWithoutPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:view-only' => true,
        ]);

        self::assertFalse(PermissionUtility::canAssignOthers());
    }

    // ==================== checkAccessForRecord Tests ====================

    public function testCheckAccessForRecordReturnsFalseWhenRecordIsNotArray(): void
    {
        self::assertFalse(PermissionUtility::checkAccessForRecord('pages', false));
        self::assertFalse(PermissionUtility::checkAccessForRecord('pages', true));
    }

    public function testCheckAccessForRecordReturnsTrueForCliUser(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['username' => '_cli_']);

        self::assertTrue(PermissionUtility::checkAccessForRecord('tx_news_domain_model_news', ['uid' => 1]));
    }

    public function testCheckAccessForRecordReturnsFalseWithoutTablesSelectPermission(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'tables_select:tx_news_domain_model_news' => false,
        ]);

        self::assertFalse(PermissionUtility::checkAccessForRecord('tx_news_domain_model_news', ['uid' => 1]));
    }

    public function testCheckAccessForRecordReturnsTrueWithTablesSelectPermissionAndNoPidOrPagesTable(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'tables_select:tx_news_domain_model_news' => true,
        ]);

        self::assertTrue(PermissionUtility::checkAccessForRecord('tx_news_domain_model_news', ['uid' => 1]));
    }

    // ==================== isStatusAllowedForUser Tests ====================

    public function testIsStatusAllowedForUserReturnsTrueWhenAllowedListEmpty(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, []);
        $this->mockConnectionPoolReturningGroupColumnValues('tx_ximatypo3contentplanner_allowed_statuses', []);

        self::assertTrue(PermissionUtility::isStatusAllowedForUser(5));
    }

    public function testIsStatusAllowedForUserSkipsTheQueryWithoutResolvedGroups(): void
    {
        $backendUser = $this->createMockBackendUser(false, ['uid' => 5]);
        $backendUser->userGroupsUID = [];
        $GLOBALS['BE_USER'] = $backendUser;

        self::assertTrue(PermissionUtility::isStatusAllowedForUser(5));
    }

    public function testRestrictionAppliesOnceGroupsAreResolved(): void
    {
        $backendUser = $this->createMockBackendUser(false, ['uid' => 5]);
        $backendUser->userGroupsUID = [];
        $GLOBALS['BE_USER'] = $backendUser;
        PermissionUtility::isStatusAllowedForUser(5);

        $backendUser->userGroupsUID = [1];
        $this->mockConnectionPoolReturningGroupColumnValues('tx_ximatypo3contentplanner_allowed_statuses', ['1,3']);

        self::assertFalse(PermissionUtility::isStatusAllowedForUser(5));
    }

    public function testIsStatusAllowedForUserReturnsTrueWhenStatusInAllowedList(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, []);
        $this->mockConnectionPoolReturningGroupColumnValues('tx_ximatypo3contentplanner_allowed_statuses', ['1,3']);

        self::assertTrue(PermissionUtility::isStatusAllowedForUser(3));
    }

    public function testIsStatusAllowedForUserReturnsFalseWhenStatusNotInAllowedList(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, []);
        $this->mockConnectionPoolReturningGroupColumnValues('tx_ximatypo3contentplanner_allowed_statuses', ['1,3']);

        self::assertFalse(PermissionUtility::isStatusAllowedForUser(9));
    }

    // ==================== isTableAllowedForUser Tests ====================

    public function testIsTableAllowedForUserReturnsTrueWhenAllowedListEmpty(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, []);
        $this->mockConnectionPoolReturningGroupColumnValues('tx_ximatypo3contentplanner_allowed_tables', []);

        self::assertTrue(PermissionUtility::isTableAllowedForUser('pages'));
    }

    public function testIsTableAllowedForUserReturnsTrueWhenTableInAllowedList(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, []);
        $this->mockConnectionPoolReturningGroupColumnValues('tx_ximatypo3contentplanner_allowed_tables', ['pages,tt_content']);

        self::assertTrue(PermissionUtility::isTableAllowedForUser('tt_content'));
    }

    public function testIsTableAllowedForUserReturnsFalseWhenTableNotInAllowedList(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, []);
        $this->mockConnectionPoolReturningGroupColumnValues('tx_ximatypo3contentplanner_allowed_tables', ['pages,tt_content']);

        self::assertFalse(PermissionUtility::isTableAllowedForUser('tx_news_domain_model_news'));
    }

    public function testAllowedValuesAreResolvedPerBackendUser(): void
    {
        $column = 'tx_ximatypo3contentplanner_allowed_tables';

        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 1]);
        $this->mockConnectionPoolReturningGroupColumnValues($column, ['pages']);
        self::assertFalse(PermissionUtility::isTableAllowedForUser('tt_content'));

        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, ['uid' => 2]);
        $this->mockConnectionPoolReturningGroupColumnValues($column, ['tt_content']);
        self::assertTrue(PermissionUtility::isTableAllowedForUser('tt_content'));
    }

    // ==================== canChangeStatus with specific status Tests ====================

    public function testCanChangeStatusReturnsTrueWhenSpecificStatusAllowed(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:status-change' => true,
        ]);
        $this->mockConnectionPoolReturningGroupColumnValues('tx_ximatypo3contentplanner_allowed_statuses', ['1,3']);

        self::assertTrue(PermissionUtility::canChangeStatus(3));
    }

    public function testCanChangeStatusReturnsFalseWhenSpecificStatusNotAllowed(): void
    {
        $GLOBALS['BE_USER'] = $this->createMockBackendUser(false, [], [
            'custom_options:tx_ximatypo3contentplanner:status-change' => true,
        ]);
        $this->mockConnectionPoolReturningGroupColumnValues('tx_ximatypo3contentplanner_allowed_statuses', ['1,3']);

        self::assertFalse(PermissionUtility::canChangeStatus(9));
    }

    /**
     * Register a fake ConnectionPool via GeneralUtility::addInstance() so that
     * getAllowedValuesFromUserGroups()'s hardcoded GeneralUtility::makeInstance(ConnectionPool::class)
     * call returns rows from be_groups without needing a real database/DI container.
     *
     * @param string[] $rowValues one row per value in the given column
     */
    private function mockConnectionPoolReturningGroupColumnValues(string $column, array $rowValues): void
    {
        $rows = array_map(static fn (string $value): array => [$column => $value], $rowValues);

        $result = $this->createMock(Result::class);
        $result->method('fetchAssociative')->willReturnOnConsecutiveCalls(...[...$rows, false]);

        $expressionBuilder = $this->createMock(ExpressionBuilder::class);
        $expressionBuilder->method('in')->willReturn('uid IN (:groups)');

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->method('select')->willReturnSelf();
        $queryBuilder->method('from')->willReturnSelf();
        $queryBuilder->method('where')->willReturnSelf();
        $queryBuilder->method('expr')->willReturn($expressionBuilder);
        $queryBuilder->method('createNamedParameter')->willReturn('placeholder');
        $queryBuilder->method('executeQuery')->willReturn($result);

        $connectionPool = $this->createMock(ConnectionPool::class);
        $connectionPool->method('getQueryBuilderForTable')->willReturn($queryBuilder);

        GeneralUtility::addInstance(ConnectionPool::class, $connectionPool);
    }

    /**
     * @return object
     */
    private function createMockBackendUser(bool $isAdmin = false, array $user = [], array $permissions = [])
    {
        return new class($isAdmin, $user, $permissions) {
            /** @var array<string, mixed> */
            public array $user;

            /** @var array<int, int> */
            public array $userGroupsUID = [1, 2];

            /**
             * @param array<string, mixed> $user
             * @param array<string, bool>  $permissions
             */
            public function __construct(private readonly bool $isAdmin, array $user, private array $permissions)
            {
                $this->user = array_merge([
                    'uid' => 1,
                    'username' => 'test_user',
                    'tx_ximatypo3contentplanner_hide' => 0,
                ], $user);
            }

            public function isAdmin(): bool
            {
                return $this->isAdmin;
            }

            public function check(string $type, string $permission): bool
            {
                if ($this->isAdmin) {
                    return true;
                }

                return $this->permissions[$type.':'.$permission] ?? false;
            }

            public function getUserId(): int
            {
                return (int) ($this->user['uid'] ?? 0);
            }
        };
    }
}

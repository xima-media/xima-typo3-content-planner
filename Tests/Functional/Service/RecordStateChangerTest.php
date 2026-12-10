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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Service;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\EventDispatcher\EventDispatcher;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{BackendUserRepository, CommentRepository, RecordRepository, RecordStateRepository};
use Xima\XimaTypo3ContentPlanner\Event\StatusChangeEvent;
use Xima\XimaTypo3ContentPlanner\Manager\{ContentPlannerFieldAuthorizer, StatusChangeManager};
use Xima\XimaTypo3ContentPlanner\Service\{RecordStateChanger, RecordStateService};
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * RecordStateChangerTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class RecordStateChangerTest extends AbstractFunctionalTestCase
{
    private RecordStateChanger $subject;
    private RecordStateRepository $states;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__.'/../Manager/Fixtures/status.csv');
        $this->importCSVDataSet(__DIR__.'/../Manager/Fixtures/pages.csv');
        $this->loginBackendUser();
        $this->subject = $this->get(RecordStateChanger::class);
        $this->states = $this->get(RecordStateRepository::class);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['autoAssignment']);
        parent::tearDown();
    }

    #[Test]
    public function changeWritesTheStateAndTheLegacyColumn(): void
    {
        self::assertTrue($this->subject->change('pages', 1, 2));

        self::assertSame(2, $this->states->find('pages', 1)?->status);
        self::assertSame(2, $this->legacyStatus(1));
    }

    #[Test]
    public function resetClearsStatusAndAssignee(): void
    {
        self::assertTrue($this->subject->change('pages', 2, null));

        self::assertNull($this->states->find('pages', 2));
        self::assertSame(0, $this->legacyStatus(2));
    }

    #[Test]
    public function assigneeOnlyChangeKeepsTheStatus(): void
    {
        $this->importCSVDataSet(__DIR__.'/../Manager/Fixtures/be_users_assignment.csv');
        self::assertTrue($this->subject->change('pages', 2, false, 11));

        $state = $this->states->find('pages', 2);
        self::assertSame(1, $state?->status);
        self::assertSame(11, $state->assignee);
    }

    #[Test]
    public function autoAssignmentAssignsTheCurrentUserOnTheFirstStatus(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['autoAssignment'] = true;

        $this->subject->change('pages', 1, 2);

        self::assertSame((int) $GLOBALS['BE_USER']->getUserId(), $this->states->find('pages', 1)?->assignee);
    }

    #[Test]
    public function aVersionInAWorkspaceChangesTheLiveRecord(): void
    {
        // The workspaces extension is not part of the test setup, which is what switches versioning on.
        $GLOBALS['TCA']['pages']['ctrl']['versioningWS'] = true;
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->insert('pages', [
            'uid' => 20, 'pid' => 1, 'title' => 'Version', 't3ver_oid' => 1, 't3ver_wsid' => 1, 't3ver_state' => 0,
            'perms_userid' => 1, 'perms_user' => 31, 'perms_group' => 31, 'perms_everybody' => 31,
        ]);

        self::assertTrue($this->subject->change('pages', 20, 2));

        self::assertSame(2, $this->states->find('pages', 1)?->status);
        self::assertNull($this->states->find('pages', 20));
    }

    #[Test]
    public function aUserWithEditRightsMayChange(): void
    {
        $this->loginAsEditor();

        self::assertTrue($this->subject->change('pages', 2, 2));
        self::assertSame(2, $this->legacyStatus(2));
    }

    #[Test]
    public function aUserWithoutTheTableInTheModifyListIsRefused(): void
    {
        $this->loginAsEditor(modifyTables: '');

        self::assertFalse($this->subject->change('pages', 2, 2));
        self::assertSame(1, $this->legacyStatus(2));
    }

    #[Test]
    public function aUserWhoMayNotEditThePageIsRefused(): void
    {
        $this->loginAsEditor();
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('pages');
        $connection->update('pages', ['perms_user' => 1, 'perms_group' => 1, 'perms_everybody' => 1], ['uid' => 2]);

        self::assertFalse($this->subject->change('pages', 2, 2));
        self::assertSame(1, $this->legacyStatus(2));
    }

    #[Test]
    public function aUserIsRefusedOnALockedRecord(): void
    {
        $this->loginAsEditor();
        $this->get(ConnectionPool::class)->getConnectionForTable('pages')->update('pages', ['editlock' => 1], ['uid' => 2]);

        self::assertFalse($this->subject->change('pages', 2, 2));
    }

    #[Test]
    public function negativeValuesAreRefused(): void
    {
        self::assertFalse($this->subject->change('pages', 2, -1));
        self::assertFalse($this->subject->change('pages', 2, false, -1));
        self::assertSame(1, $this->legacyStatus(2));
    }

    #[Test]
    public function anAssigneeWhoCannotBeAssignedIsRefused(): void
    {
        self::assertFalse($this->subject->change('pages', 2, false, 99999));
        self::assertSame(5, $this->legacyAssignee(2));
    }

    #[Test]
    public function unknownRecordIsRefused(): void
    {
        self::assertFalse($this->subject->change('pages', 999, 2));
    }

    #[Test]
    public function nothingRequestedIsRefused(): void
    {
        self::assertFalse($this->subject->change('pages', 1));
    }

    #[Test]
    public function changeDispatchesTheStatusChangeEventOnceAndNotWhenNothingChanges(): void
    {
        $dispatcher = $this->createMock(EventDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatch')->with(self::isInstanceOf(StatusChangeEvent::class));
        $changer = new RecordStateChanger(
            $this->get(RecordRepository::class),
            $this->get(BackendUserRepository::class),
            $this->get(RecordStateService::class),
            new StatusChangeManager(
                $dispatcher,
                $this->get(RecordRepository::class),
                $this->get(CommentRepository::class),
                $this->get(RecordStateService::class),
                $this->get(ContentPlannerFieldAuthorizer::class),
            ),
        );

        $changer->change('pages', 1, 2);
        // Page 2 already has status 1: no second event.
        $changer->change('pages', 2, 1);
    }

    private function loginAsEditor(string $modifyTables = 'pages'): void
    {
        $this->importCSVDataSet(__DIR__.'/../Manager/Fixtures/be_users_assignment.csv');
        $this->get(ConnectionPool::class)->getConnectionForTable('be_groups')->update('be_groups', ['tables_modify' => $modifyTables], ['uid' => 13]);
        $this->setUpBackendUser(13);
    }

    private function legacyStatus(int $uid): int
    {
        return (int) $this->get(ConnectionPool::class)->getConnectionForTable('pages')
            ->select([Configuration::FIELD_STATUS], 'pages', ['uid' => $uid])->fetchOne();
    }

    private function legacyAssignee(int $uid): int
    {
        return (int) $this->get(ConnectionPool::class)->getConnectionForTable('pages')
            ->select([Configuration::FIELD_ASSIGNEE], 'pages', ['uid' => $uid])->fetchOne();
    }
}

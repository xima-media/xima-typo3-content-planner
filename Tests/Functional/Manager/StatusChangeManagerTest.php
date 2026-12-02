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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Manager;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\EventDispatcher\EventDispatcher;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{CommentRepository, RecordRepository};
use Xima\XimaTypo3ContentPlanner\Event\StatusChangeEvent;
use Xima\XimaTypo3ContentPlanner\Manager\StatusChangeManager;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * StatusChangeManagerTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class StatusChangeManagerTest extends AbstractFunctionalTestCase
{
    private StatusChangeManager $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__.'/Fixtures/status.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/tt_content.csv');
        $this->loginBackendUser();
        $this->subject = $this->get(StatusChangeManager::class);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['autoAssignment']);
        unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['clearCommentsOnStatusReset']);
        unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['resetContentElementStatusOnPageReset']);
        parent::tearDown();
    }

    #[Test]
    public function processContentPlannerFieldsDoesNothingWithoutStatusField(): void
    {
        $fields = ['title' => 'unchanged'];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 1);

        self::assertSame(['title' => 'unchanged'], $fields);
    }

    #[Test]
    public function processContentPlannerFieldsConvertsEmptyStatusToNull(): void
    {
        $fields = [Configuration::FIELD_STATUS => ''];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 1);

        self::assertNull($fields[Configuration::FIELD_STATUS]);
    }

    #[Test]
    public function processContentPlannerFieldsKeepsStatusForAdmin(): void
    {
        $fields = [Configuration::FIELD_STATUS => 2];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 1);

        self::assertSame(2, $fields[Configuration::FIELD_STATUS]);
    }

    #[Test]
    public function processContentPlannerFieldsResetClearsAssignee(): void
    {
        $fields = [Configuration::FIELD_STATUS => '', Configuration::FIELD_ASSIGNEE => 5];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 2);

        self::assertNull($fields[Configuration::FIELD_STATUS]);
        self::assertNull($fields[Configuration::FIELD_ASSIGNEE]);
    }

    #[Test]
    public function processContentPlannerFieldsReturnsEarlyForUnknownRecord(): void
    {
        $fields = [Configuration::FIELD_STATUS => 2];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 999);

        // No record found, but the status field is still normalised/kept.
        self::assertSame(2, $fields[Configuration::FIELD_STATUS]);
    }

    #[Test]
    public function clearStatusOfExtensionRecordsClearsAllStatusForTable(): void
    {
        $this->subject->clearStatusOfExtensionRecords('tt_content');

        $rows = $this->getConnectionPool()
            ->getConnectionForTable('tt_content')
            ->select(['uid', Configuration::FIELD_STATUS], 'tt_content')
            ->fetchAllAssociative();

        foreach ($rows as $row) {
            self::assertNull($row[Configuration::FIELD_STATUS]);
        }
    }

    #[Test]
    public function clearStatusOfExtensionRecordsClearsOnlyMatchingPid(): void
    {
        $this->subject->clearStatusOfExtensionRecords('tt_content', pid: 2);

        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        $statusUid1 = $connection->select(['tx_ximatypo3contentplanner_status'], 'tt_content', ['uid' => 1])
            ->fetchOne();

        self::assertNull($statusUid1);
    }

    #[Test]
    public function clearStatusOfExtensionRecordsClearsOnlyMatchingStatus(): void
    {
        $this->subject->clearStatusOfExtensionRecords('tt_content', status: 1);

        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        $statusUid2 = $connection->select(['tx_ximatypo3contentplanner_status'], 'tt_content', ['uid' => 2])
            ->fetchOne();

        // Record 2 had status 2, which does not match the filter, so it stays.
        self::assertSame(2, (int) $statusUid2);
    }

    #[Test]
    public function processContentPlannerFieldsClearsCommentsOnStatusResetWhenFeatureEnabled(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $this->enableFeature('clearCommentsOnStatusReset');

        $fields = [Configuration::FIELD_STATUS => ''];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 2);
        $this->subject->applyStatusChangeSideEffects('pages', 2, $fields);

        $comment = $this->get(CommentRepository::class)->findByUid(1);
        self::assertFalse($comment, 'comment must be soft-deleted when the feature is enabled');
    }

    #[Test]
    public function processContentPlannerFieldsAloneHasNoSideEffects(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $this->enableFeature('clearCommentsOnStatusReset');
        $this->enableFeature('resetContentElementStatusOnPageReset');

        $fields = [Configuration::FIELD_STATUS => ''];
        $this->subject->processContentPlannerFields($fields, 'pages', 2);

        self::assertIsArray($this->get(CommentRepository::class)->findByUid(1), 'comments may only go once the core has written the record');
        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        self::assertSame(1, (int) $connection->select(['tx_ximatypo3contentplanner_status'], 'tt_content', ['uid' => 1])->fetchOne());
    }

    #[Test]
    public function applyStatusChangeSideEffectsIsANoOpWithoutPriorProcessing(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $this->enableFeature('clearCommentsOnStatusReset');

        $this->subject->applyStatusChangeSideEffects('pages', 2, [Configuration::FIELD_STATUS => null]);

        self::assertIsArray($this->get(CommentRepository::class)->findByUid(1));
    }

    #[Test]
    public function processContentPlannerFieldsKeepsCommentsOnStatusResetWhenFeatureDisabled(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $fields = [Configuration::FIELD_STATUS => ''];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 2);
        $this->subject->applyStatusChangeSideEffects('pages', 2, $fields);

        $comment = $this->get(CommentRepository::class)->findByUid(1);
        self::assertIsArray($comment, 'comment must survive the reset when the feature is disabled');
    }

    #[Test]
    public function processContentPlannerFieldsAutoAssignsCurrentUserWhenFeatureEnabledAndNoPriorStatus(): void
    {
        $this->enableFeature('autoAssignment');

        // Page 1 has no status/assignee before this change.
        $fields = [Configuration::FIELD_STATUS => 2];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 1);

        self::assertSame(1, $fields[Configuration::FIELD_ASSIGNEE]);
    }

    #[Test]
    public function processContentPlannerFieldsDoesNotAutoAssignWhenAssigneeAlreadyProvided(): void
    {
        $this->enableFeature('autoAssignment');

        $fields = [Configuration::FIELD_STATUS => 2, Configuration::FIELD_ASSIGNEE => 9];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 1);

        self::assertSame(9, $fields[Configuration::FIELD_ASSIGNEE]);
    }

    #[Test]
    public function processContentPlannerFieldsDoesNotAutoAssignWhenRecordHadStatusBefore(): void
    {
        $this->enableFeature('autoAssignment');

        // Page 2 already had status 1 before this change.
        $fields = [Configuration::FIELD_STATUS => 2];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 2);

        self::assertArrayNotHasKey(Configuration::FIELD_ASSIGNEE, $fields);
    }

    #[Test]
    public function processContentPlannerFieldsDoesNotAutoAssignWhenFeatureDisabled(): void
    {
        $fields = [Configuration::FIELD_STATUS => 2];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 1);

        self::assertArrayNotHasKey(Configuration::FIELD_ASSIGNEE, $fields);
    }

    #[Test]
    public function processContentPlannerFieldsDispatchesStatusChangeEventWhenStatusChanges(): void
    {
        $dispatcher = $this->createMock(EventDispatcher::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(StatusChangeEvent::class));
        $manager = new StatusChangeManager(
            $dispatcher,
            $this->get(RecordRepository::class),
            $this->get(CommentRepository::class),
            $this->get(ConnectionPool::class),
        );

        // Page 1 has no status before, so setting it to 2 is a real change.
        $fields = [Configuration::FIELD_STATUS => 2];
        $fields = $manager->processContentPlannerFields($fields, 'pages', 1);
        $manager->applyStatusChangeSideEffects('pages', 1, $fields);
    }

    #[Test]
    public function processContentPlannerFieldsDoesNotDispatchEventWhenStatusUnchanged(): void
    {
        $dispatcher = $this->createMock(EventDispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $manager = new StatusChangeManager(
            $dispatcher,
            $this->get(RecordRepository::class),
            $this->get(CommentRepository::class),
            $this->get(ConnectionPool::class),
        );

        // Page 2 already has status 1.
        $fields = [Configuration::FIELD_STATUS => 1];
        $fields = $manager->processContentPlannerFields($fields, 'pages', 2);
        $manager->applyStatusChangeSideEffects('pages', 2, $fields);
    }

    #[Test]
    public function processContentPlannerFieldsResetsContentElementStatusOnPageResetWhenFeatureEnabled(): void
    {
        $this->enableFeature('resetContentElementStatusOnPageReset');

        // Page 2 has status 1 before; tt_content uid 1 and 2 (pid 2) carry statuses too.
        $fields = [Configuration::FIELD_STATUS => ''];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 2);
        $this->subject->applyStatusChangeSideEffects('pages', 2, $fields);

        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        self::assertNull($connection->select(['tx_ximatypo3contentplanner_status'], 'tt_content', ['uid' => 1])->fetchOne());
        self::assertNull($connection->select(['tx_ximatypo3contentplanner_status'], 'tt_content', ['uid' => 2])->fetchOne());
    }

    #[Test]
    public function processContentPlannerFieldsKeepsContentElementStatusOnPageResetWhenFeatureDisabled(): void
    {
        $fields = [Configuration::FIELD_STATUS => ''];
        $fields = $this->subject->processContentPlannerFields($fields, 'pages', 2);
        $this->subject->applyStatusChangeSideEffects('pages', 2, $fields);

        $connection = $this->getConnectionPool()->getConnectionForTable('tt_content');
        self::assertSame(1, (int) $connection->select(['tx_ximatypo3contentplanner_status'], 'tt_content', ['uid' => 1])->fetchOne());
    }

    #[Test]
    public function processContentPlannerFieldsKeepsAssigneeOnlyChangeForAdmin(): void
    {
        $fields = $this->subject->processContentPlannerFields([Configuration::FIELD_ASSIGNEE => 12], 'pages', 1);

        self::assertSame(12, $fields[Configuration::FIELD_ASSIGNEE]);
    }

    #[Test]
    public function processContentPlannerFieldsAllowsAssigningSelfWithAssignSelfPermission(): void
    {
        $this->loginAssignmentUser(11);

        $fields = $this->subject->processContentPlannerFields([Configuration::FIELD_ASSIGNEE => 11], 'pages', 1);

        self::assertSame(11, $fields[Configuration::FIELD_ASSIGNEE]);
    }

    #[Test]
    public function processContentPlannerFieldsRejectsAssigningOthersWithAssignSelfPermission(): void
    {
        $this->loginAssignmentUser(11);

        $fields = $this->subject->processContentPlannerFields([Configuration::FIELD_ASSIGNEE => 12], 'pages', 1);

        self::assertArrayNotHasKey(Configuration::FIELD_ASSIGNEE, $fields);
    }

    #[Test]
    public function processContentPlannerFieldsRejectsAssigningSelfWithoutAssignmentPermission(): void
    {
        $this->loginAssignmentUser(13);

        $fields = $this->subject->processContentPlannerFields([Configuration::FIELD_ASSIGNEE => 13], 'pages', 1);

        self::assertArrayNotHasKey(Configuration::FIELD_ASSIGNEE, $fields);
    }

    #[Test]
    public function processContentPlannerFieldsAllowsAssigningOthersAndSelfWithAssignOthersPermission(): void
    {
        $this->loginAssignmentUser(12);

        $others = $this->subject->processContentPlannerFields([Configuration::FIELD_ASSIGNEE => 11], 'pages', 1);
        $self = $this->subject->processContentPlannerFields([Configuration::FIELD_ASSIGNEE => 12], 'pages', 1);

        self::assertSame(11, $others[Configuration::FIELD_ASSIGNEE]);
        self::assertSame(12, $self[Configuration::FIELD_ASSIGNEE]);
    }

    #[Test]
    public function processContentPlannerFieldsAllowsUnassigningSelfWithAssignSelfPermission(): void
    {
        $this->loginAssignmentUser(11);

        // Page 3 is assigned to user 11.
        $fields = $this->subject->processContentPlannerFields([Configuration::FIELD_ASSIGNEE => ''], 'pages', 3);

        self::assertArrayHasKey(Configuration::FIELD_ASSIGNEE, $fields);
        self::assertNull($fields[Configuration::FIELD_ASSIGNEE]);
    }

    #[Test]
    public function processContentPlannerFieldsRejectsUnassigningOthersWithAssignSelfPermission(): void
    {
        $this->loginAssignmentUser(11);

        // Page 2 is assigned to user 5.
        $fields = $this->subject->processContentPlannerFields([Configuration::FIELD_ASSIGNEE => ''], 'pages', 2);

        self::assertArrayNotHasKey(Configuration::FIELD_ASSIGNEE, $fields);
    }

    #[Test]
    public function processContentPlannerFieldsRejectsUnassigningOthersOnHiddenRecord(): void
    {
        $this->loginAssignmentUser(11);

        // Page 4 is hidden and assigned to user 5.
        $fields = $this->subject->processContentPlannerFields([Configuration::FIELD_ASSIGNEE => ''], 'pages', 4);

        self::assertArrayNotHasKey(Configuration::FIELD_ASSIGNEE, $fields);
    }

    #[Test]
    public function processContentPlannerFieldsRejectsUnassigningOthersOnExpiredRecord(): void
    {
        $this->loginAssignmentUser(11);

        // Page 5 has an end time in the past and is assigned to user 5.
        $fields = $this->subject->processContentPlannerFields([Configuration::FIELD_ASSIGNEE => ''], 'pages', 5);

        self::assertArrayNotHasKey(Configuration::FIELD_ASSIGNEE, $fields);
    }

    #[Test]
    public function processContentPlannerFieldsRejectsUnassigningWithoutAssignmentPermission(): void
    {
        $this->loginAssignmentUser(13);

        $fields = $this->subject->processContentPlannerFields([Configuration::FIELD_ASSIGNEE => ''], 'pages', 3);

        self::assertArrayNotHasKey(Configuration::FIELD_ASSIGNEE, $fields);
    }

    #[Test]
    public function processContentPlannerFieldsAllowsUnassigningOthersWithAssignOthersPermission(): void
    {
        $this->loginAssignmentUser(12);

        $fields = $this->subject->processContentPlannerFields([Configuration::FIELD_ASSIGNEE => ''], 'pages', 2);

        self::assertNull($fields[Configuration::FIELD_ASSIGNEE]);
    }

    #[Test]
    public function processContentPlannerFieldsRejectsAssigneeButKeepsStatusWhenBothAreSent(): void
    {
        $this->loginAssignmentUser(11);

        $fields = $this->subject->processContentPlannerFields([
            Configuration::FIELD_STATUS => 2,
            Configuration::FIELD_ASSIGNEE => 12,
        ], 'pages', 1);

        self::assertSame(2, $fields[Configuration::FIELD_STATUS]);
        self::assertArrayNotHasKey(Configuration::FIELD_ASSIGNEE, $fields);
    }

    #[Test]
    public function processContentPlannerFieldsKeepsAssigneeWithStatusWhenAllowed(): void
    {
        $this->loginAssignmentUser(11);

        $fields = $this->subject->processContentPlannerFields([
            Configuration::FIELD_STATUS => 2,
            Configuration::FIELD_ASSIGNEE => 11,
        ], 'pages', 1);

        self::assertSame(2, $fields[Configuration::FIELD_STATUS]);
        self::assertSame(11, $fields[Configuration::FIELD_ASSIGNEE]);
    }

    private function loginAssignmentUser(int $userUid): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/be_users_assignment.csv');
        $this->setUpBackendUser($userUid);
    }

    /**
     * ExtensionConfiguration::get() reads straight from $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'],
     * so toggling a feature for a test is a direct global write (see also ExtensionUtilityTest).
     * Values are reset in tearDown().
     */
    private function enableFeature(string $feature): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY][$feature] = true;
    }
}

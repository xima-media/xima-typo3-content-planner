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
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\WatchSource;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{CommentRepository, RecordRepository, RecordStateRepository};
use Xima\XimaTypo3ContentPlanner\Event\{CommentCreatedEvent, CommentResolvedEvent};
use Xima\XimaTypo3ContentPlanner\Hooks\DataHandlerHook;
use Xima\XimaTypo3ContentPlanner\Manager\StatusDefaultManager;
use Xima\XimaTypo3ContentPlanner\Service\Notification\ContentChangeNotificationService;
use Xima\XimaTypo3ContentPlanner\Service\{RecordStateService, WatcherService};
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

use function sprintf;

/**
 * DataHandlerHookTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class DataHandlerHookTest extends AbstractFunctionalTestCase
{
    /**
     * The table name is spelled out rather than taken from Configuration::TABLE_STATUS on
     * purpose. This is what the DataHandler actually passes, and the bug being guarded
     * against was precisely that the constant did not match it — feeding the constant in
     * here would compare it with itself and pass no matter what it holds.
     */
    private const STATUS_TABLE = 'tx_ximatypo3contentplanner_domain_model_status';

    protected function setUp(): void
    {
        parent::setUp();
        $this->loginBackendUser();
    }

    #[Test]
    public function deletingAStatusClearsItFromEveryTrackedRecord(): void
    {
        $this->importSharedDataSet('status.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/status_pages.csv');
        self::assertSame(1, $this->statusOfPage(1), 'fixture must start with page 1 on status 1');

        $this->deleteStatus(1);

        // Without this, records keep pointing at a status whose row is gone — the annotation
        // survives its own definition.
        self::assertNull($this->statusOfPage(1), 'deleting a status must clear it from records');
    }

    #[Test]
    public function deletingAStatusLeavesOtherStatusesAlone(): void
    {
        $this->importSharedDataSet('status.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/status_pages.csv');
        self::assertSame(3, $this->statusOfPage(2), 'fixture must start with page 2 on status 3');

        $this->deleteStatus(1);

        // The cleanup is scoped to the deleted status, not a blanket reset.
        self::assertSame(3, $this->statusOfPage(2));
    }

    #[Test]
    public function checkCommentResolvedSetsServerSideValuesWhenPermitted(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $fields = ['resolved_date' => 999999];

        // Admin (uid 1, logged in via setUp()) is always permitted to resolve comments.
        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 1, $dataHandler);

        self::assertSame(1, $fields['resolved_user']);
        self::assertGreaterThan(0, $fields['resolved_date']);
    }

    #[Test]
    public function checkCommentResolvedRemovesFieldsWhenNotPermitted(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $this->setUpBackendUser(2);
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $fields = ['resolved_date' => 999999];

        // Editor (uid 2) has no group permissions at all, so resolving must be blocked.
        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 1, $dataHandler);

        self::assertArrayNotHasKey('resolved_date', $fields);
        self::assertArrayNotHasKey('resolved_user', $fields);
    }

    #[Test]
    public function checkCommentResolvedUnresolvesWhenResolvedDateIsZero(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $fields = ['resolved_date' => 0, 'resolved_user' => 5];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 1, $dataHandler);

        self::assertSame(0, $fields['resolved_date']);
        self::assertSame(0, $fields['resolved_user']);
    }

    #[Test]
    public function checkCommentEditedMarksEditedWhenContentChangedAndPermitted(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $fields = ['content' => 'Edited content'];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 1, $dataHandler);

        self::assertSame(1, $fields['edited']);
    }

    #[Test]
    public function checkCommentEditedSkipsWhenContentUnchanged(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $fields = ['content' => 'Root comment'];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 1, $dataHandler);

        self::assertArrayNotHasKey('edited', $fields);
    }

    #[Test]
    public function checkCommentEditedSkipsWhenTheTodoToggleMarkerIsPresent(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        // Content differs from the fixture's "Root comment" - would set "edited" without
        // the marker (CommentTodoController::toggleTodoAction() sets it for a checkbox
        // toggle, which must not count as a text edit).
        $fields = ['content' => 'Root comment with a toggled checkbox', '__todoToggle' => true];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 1, $dataHandler);

        self::assertArrayNotHasKey('edited', $fields);
    }

    #[Test]
    public function checkCommentEditedRemovesContentWhenEditingForeignCommentWithoutPermission(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $this->setUpBackendUser(2);
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        // Comment uid 1 is authored by user 1; editor (uid 2) has no comment-edit-foreign permission.
        $fields = ['content' => 'Hijacked content'];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 1, $dataHandler);

        self::assertArrayNotHasKey('content', $fields);
    }

    #[Test]
    public function flattenNestedReplyRedirectsToRootWhenParentIsAlreadyAReply(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $dataHandler = $this->startedDataHandler();
        // Comment uid 2 is itself a reply to root comment uid 1.
        $fields = ['content' => 'reply to a reply', 'foreign_table' => 'pages', 'foreign_uid' => 10, 'parent_uid' => 2];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 'NEW1', $dataHandler);

        self::assertSame(1, $fields['parent_uid']);
    }

    #[Test]
    public function flattenNestedReplyDemotesToRootWhenParentWasDeleted(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dataHandler = $this->startedDataHandler();
        // Comment uid 3 is deleted, so findByUid() cannot resolve it.
        $fields = ['content' => 'orphaned reply', 'parent_uid' => 3];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 'NEW2', $dataHandler);

        self::assertSame(0, $fields['parent_uid']);
    }

    #[Test]
    public function flattenNestedReplyLeavesRootParentUnchanged(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $dataHandler = $this->startedDataHandler();
        // Comment uid 1 is a root comment (parent_uid 0), so no redirection is needed.
        $fields = ['content' => 'reply to root', 'foreign_table' => 'pages', 'foreign_uid' => 10, 'parent_uid' => 1];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 'NEW3', $dataHandler);

        self::assertSame(1, $fields['parent_uid']);
    }

    #[Test]
    public function fixNewCommentEntrySetsCurrentUserAsAuthorWhenNoneIsGiven(): void
    {
        $dataHandler = $this->startedDataHandler();
        $fields = ['content' => 'comment from the form', 'parent_uid' => 0];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 'NEW4', $dataHandler);

        self::assertSame(1, $fields['author']);
    }

    #[Test]
    public function fixNewCommentEntryKeepsAuthorProvidedByProgrammaticWrite(): void
    {
        $dataHandler = $this->startedDataHandler();
        $fields = ['content' => 'comment from the API', 'parent_uid' => 0, 'author' => 2];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 'NEW5', $dataHandler);

        self::assertSame(2, $fields['author']);
    }

    #[Test]
    public function fixNewCommentEntryTreatsAnEmptyAuthorAsNoAttribution(): void
    {
        // isset() would accept these as "an author was provided" and leave the comment authorless.
        foreach ([0, '0', ''] as $index => $emptyAuthor) {
            $dataHandler = $this->startedDataHandler();
            $newId = 'NEW6'.$index;
            $fields = ['content' => 'comment', 'parent_uid' => 0, 'author' => $emptyAuthor];

            $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, $newId, $dataHandler);

            self::assertSame(1, $fields['author'], sprintf('author %s must fall back to the current user', var_export($emptyAuthor, true)));
        }
    }

    #[Test]
    public function dispatchCommentCreatedEventFallsBackToCurrentUserForEmptyAuthor(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static fn (CommentCreatedEvent $event): bool => 1 === $event->getAuthorUid()));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->substNEWwithIDs = ['NEW1' => 42];
        $fieldArray = ['foreign_table' => 'pages', 'foreign_uid' => 10, 'author' => 0];

        $this->createHookWithDispatcher($dispatcher)->processDatamap_afterDatabaseOperations('new', Configuration::TABLE_COMMENT, 'NEW1', $fieldArray, $dataHandler);
    }

    #[Test]
    public function dispatchCommentCreatedEventReportsAuthorFromFieldArray(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static fn (CommentCreatedEvent $event): bool => 2 === $event->getAuthorUid()));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->substNEWwithIDs = ['NEW1' => 42];
        $fieldArray = ['foreign_table' => 'pages', 'foreign_uid' => 10, 'author' => 2];

        $this->createHookWithDispatcher($dispatcher)->processDatamap_afterDatabaseOperations('new', Configuration::TABLE_COMMENT, 'NEW1', $fieldArray, $dataHandler);
    }

    #[Test]
    public function dispatchCommentCreatedEventDispatchesWhenNewCommentIsSaved(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static fn (CommentCreatedEvent $event): bool => 'pages' === $event->getTable()
                && 10 === $event->getRecordUid()
                && 42 === $event->getCommentUid()
                && 1 === $event->getAuthorUid()));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->substNEWwithIDs = ['NEW1' => 42];
        $fieldArray = ['foreign_table' => 'pages', 'foreign_uid' => 10];

        $this->createHookWithDispatcher($dispatcher)->processDatamap_afterDatabaseOperations('new', Configuration::TABLE_COMMENT, 'NEW1', $fieldArray, $dataHandler);
    }

    #[Test]
    public function dispatchCommentCreatedEventSkipsWhenForeignFieldsAreMissing(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->substNEWwithIDs = ['NEW1' => 42];
        $fieldArray = [];

        $this->createHookWithDispatcher($dispatcher)->processDatamap_afterDatabaseOperations('new', Configuration::TABLE_COMMENT, 'NEW1', $fieldArray, $dataHandler);
    }

    #[Test]
    public function dispatchCommentResolvedEventDispatchesWhenResolvedDateIsSet(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(CommentResolvedEvent::class));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $fieldArray = ['resolved_date' => time()];

        $this->createHookWithDispatcher($dispatcher)->processDatamap_afterDatabaseOperations('update', Configuration::TABLE_COMMENT, 1, $fieldArray, $dataHandler);
    }

    #[Test]
    public function dispatchCommentResolvedEventSkipsWhenResolvedDateIsZero(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $fieldArray = ['resolved_date' => 0];

        $this->createHookWithDispatcher($dispatcher)->processDatamap_afterDatabaseOperations('update', Configuration::TABLE_COMMENT, 1, $fieldArray, $dataHandler);
    }

    #[Test]
    public function updateCommentCountRelationUpdatesCountUsingDirectForeignFields(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $fieldArray = ['foreign_table' => 'pages', 'foreign_uid' => 10];

        $this->createHook()->processDatamap_afterDatabaseOperations('update', Configuration::TABLE_COMMENT, 5, $fieldArray, $dataHandler);

        $record = $this->get(RecordRepository::class)->findByUid('pages', 10);
        self::assertIsArray($record);
        // Comments uid 1 and 2 target page 10 and are open/non-deleted; uid 3 is deleted and excluded.
        self::assertSame(2, (int) $record['tx_ximatypo3contentplanner_comments']);
    }

    #[Test]
    public function updateCommentCountRelationFallsBackToSavedCommentForNewReplies(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->substNEWwithIDs = ['NEW5' => 1];
        $fieldArray = [];

        $this->createHook()->processDatamap_afterDatabaseOperations('new', Configuration::TABLE_COMMENT, 'NEW5', $fieldArray, $dataHandler);

        $record = $this->get(RecordRepository::class)->findByUid('pages', 10);
        self::assertIsArray($record);
        self::assertSame(2, (int) $record['tx_ximatypo3contentplanner_comments']);
    }

    #[Test]
    public function updateCommentCountRelationUpdatesCountOnResolveWithoutDirectForeignFields(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $fieldArray = ['resolved_date' => time()];

        $this->createHook()->processDatamap_afterDatabaseOperations('update', Configuration::TABLE_COMMENT, 1, $fieldArray, $dataHandler);

        $record = $this->get(RecordRepository::class)->findByUid('pages', 10);
        self::assertIsArray($record);
        self::assertSame(2, (int) $record['tx_ximatypo3contentplanner_comments']);
    }

    #[Test]
    public function afterDatabaseOperationsRefreshesPageTreeWhenPageStatusChanges(): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $fieldArray = [Configuration::FIELD_STATUS => 2];

        // BackendUtility::setUpdateSignal() requires a real backend user session, present via
        // setUp()'s loginBackendUser(). Exercising this line is the point of the test.
        $this->createHook()->processDatamap_afterDatabaseOperations('update', 'pages', 1, $fieldArray, $dataHandler);

        self::expectNotToPerformAssertions();
    }

    #[Test]
    public function contentChangeNotificationIsSkippedWhenTheFeatureFlagIsOffByDefault(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CHANNEL_DATABASE, '1');
        $this->get(WatcherService::class)->watch('pages', 10, 2, WatchSource::Manual);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $this->get(DataHandlerHook::class)->processDatamap_afterDatabaseOperations('update', 'pages', 10, ['title' => 'Updated'], $dataHandler);

        self::assertCount(0, $this->fetchContentChangeNotifications());
    }

    #[Test]
    public function contentChangeNotificationFiresImmediatelyOnALiveSaveWhenEnabledAndWatched(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CONTENT_CHANGED, '1');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CHANNEL_DATABASE, '1');
        $this->get(WatcherService::class)->watch('pages', 10, 2, WatchSource::Manual);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $this->get(DataHandlerHook::class)->processDatamap_afterDatabaseOperations('update', 'pages', 10, ['title' => 'Updated'], $dataHandler);

        self::assertCount(1, $this->fetchContentChangeNotifications());
    }

    #[Test]
    public function contentChangeNotificationSkipsRecordsWithNoWatchersEvenWhenEnabled(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CONTENT_CHANGED, '1');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CHANNEL_DATABASE, '1');

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $this->get(DataHandlerHook::class)->processDatamap_afterDatabaseOperations('update', 'pages', 10, ['title' => 'Updated'], $dataHandler);

        self::assertCount(0, $this->fetchContentChangeNotifications());
    }

    #[Test]
    public function contentChangeNotificationIgnoresANoOpSaveWithAnEmptyFieldArray(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CONTENT_CHANGED, '1');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CHANNEL_DATABASE, '1');
        $this->get(WatcherService::class)->watch('pages', 10, 2, WatchSource::Manual);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $this->get(DataHandlerHook::class)->processDatamap_afterDatabaseOperations('update', 'pages', 10, [], $dataHandler);

        self::assertCount(0, $this->fetchContentChangeNotifications());
    }

    #[Test]
    public function contentChangeNotificationIsDeferredDuringAWorkspaceSaveAndFiresOnPublishInstead(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CONTENT_CHANGED, '1');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CHANNEL_DATABASE, '1');
        $this->get(WatcherService::class)->watch('pages', 10, 2, WatchSource::Manual);

        // Simulate editing inside a workspace: the save must not notify yet.
        $this->currentBackendUser()->workspace = 3;
        $draftDataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $this->get(DataHandlerHook::class)->processDatamap_afterDatabaseOperations('update', 'pages', 10, ['title' => 'Draft edit'], $draftDataHandler);
        self::assertCount(0, $this->fetchContentChangeNotifications(), 'a workspace save must not notify immediately');

        // Publishing (cmd[table][liveUid]['version'] = ['action' => 'swap', ...]) is the trigger instead.
        $publishDataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $this->get(DataHandlerHook::class)->processCmdmap_postProcess(
            'version',
            'pages',
            10,
            ['action' => 'swap', 'swapWith' => 999],
            $publishDataHandler,
        );

        self::assertCount(1, $this->fetchContentChangeNotifications(), 'publishing must notify exactly once');
    }

    #[Test]
    public function contentChangeNotificationIgnoresARefusedSwap(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages_pending_version.csv');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CONTENT_CHANGED, '1');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CHANNEL_DATABASE, '1');
        $this->get(WatcherService::class)->watch('pages', 10, 2, WatchSource::Manual);

        // EXT:workspaces deletes the version row on success, so a row still in workspace 3 means the swap was refused.
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $this->get(DataHandlerHook::class)->processCmdmap_postProcess('version', 'pages', 10, ['action' => 'swap', 'swapWith' => 11], $dataHandler);

        self::assertCount(0, $this->fetchContentChangeNotifications());
    }

    #[Test]
    public function contentChangeNotificationIgnoresASwapOfAMissingRecord(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CONTENT_CHANGED, '1');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CHANNEL_DATABASE, '1');
        $this->get(WatcherService::class)->watch('pages', 9999, 2, WatchSource::Manual);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $this->get(DataHandlerHook::class)->processCmdmap_postProcess('version', 'pages', 9999, ['action' => 'swap', 'swapWith' => 10000], $dataHandler);

        self::assertCount(0, $this->fetchContentChangeNotifications());
    }

    #[Test]
    public function contentChangeNotificationIgnoresNonSwapVersionCommands(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CONTENT_CHANGED, '1');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CHANNEL_DATABASE, '1');
        $this->get(WatcherService::class)->watch('pages', 10, 2, WatchSource::Manual);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $this->get(DataHandlerHook::class)->processCmdmap_postProcess('version', 'pages', 10, ['action' => 'new'], $dataHandler);

        self::assertCount(0, $this->fetchContentChangeNotifications());
    }

    #[Test]
    public function contentChangeNotificationOnAContentElementAlsoNotifiesThePagesWatchers(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/tt_content.csv');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CONTENT_CHANGED, '1');
        $this->enableExtensionFeature(Configuration::FEATURE_NOTIFICATION_CHANNEL_DATABASE, '1');
        $this->enableExtensionFeature('enableContentElementSupport', '1');
        $this->get(WatcherService::class)->watch('pages', 10, 2, WatchSource::Manual);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $this->get(DataHandlerHook::class)->processDatamap_afterDatabaseOperations('update', 'tt_content', 100, ['header' => 'Updated'], $dataHandler);

        $rows = $this->fetchContentChangeNotifications();
        self::assertCount(1, $rows);
        self::assertSame('pages', $rows[0]['tablename']);
        self::assertSame(10, (int) $rows[0]['record_uid']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchContentChangeNotifications(): array
    {
        return $this->getConnectionPool()
            ->getConnectionForTable(Configuration::TABLE_NOTIFICATION)
            ->select(['*'], Configuration::TABLE_NOTIFICATION, ['event_type' => 'content_changed'])
            ->fetchAllAssociative();
    }

    /**
     * Goes through the real DataHandler as the admin from setUp(), so the hook instance and its
     * cache come from the container, as in production.
     */
    private function deleteStatus(int $uid): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], [self::STATUS_TABLE => [$uid => ['delete' => 1]]]);
        $dataHandler->process_cmdmap();
        self::assertSame([], $dataHandler->errorLog);
    }

    private function statusOfPage(int $uid): ?int
    {
        return $this->get(RecordStateRepository::class)->find('pages', $uid)?->status;
    }

    /**
     * The core starts the DataHandler before any hook runs, which is what hands it the acting user.
     */
    private function startedDataHandler(): DataHandler
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], []);

        return $dataHandler;
    }

    private function createHook(): DataHandlerHook
    {
        return new DataHandlerHook(
            $this->createMock(FrontendInterface::class),
            $this->get(RecordRepository::class),
            $this->get(CommentRepository::class),
            $this->get(EventDispatcherInterface::class),
            $this->get(StatusDefaultManager::class),
            $this->get(ContentChangeNotificationService::class),
            $this->get(Context::class),
            $this->get(RecordStateService::class),
        );
    }

    private function createHookWithDispatcher(EventDispatcherInterface $dispatcher): DataHandlerHook
    {
        return new DataHandlerHook(
            $this->createMock(FrontendInterface::class),
            $this->get(RecordRepository::class),
            $this->get(CommentRepository::class),
            $dispatcher,
            $this->get(StatusDefaultManager::class),
            $this->get(ContentChangeNotificationService::class),
            $this->get(Context::class),
            $this->get(RecordStateService::class),
        );
    }
}

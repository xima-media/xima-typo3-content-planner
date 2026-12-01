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
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{CommentRepository, RecordRepository};
use Xima\XimaTypo3ContentPlanner\Event\{CommentCreatedEvent, CommentResolvedEvent};
use Xima\XimaTypo3ContentPlanner\Hooks\DataHandlerHook;
use Xima\XimaTypo3ContentPlanner\Manager\StatusChangeManager;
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
    public function deletingAStatusIsVisibleToTheNextCachedRead(): void
    {
        $this->importSharedDataSet('status.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/status_pages.csv');
        $recordRepository = $this->get(RecordRepository::class);

        // Warm the listing cache while page 1 still reports status 1.
        self::assertSame(1, $this->cachedStatusOfPage($recordRepository, 1));

        $this->deleteStatusWithRealCache(1);

        // The clearing is a raw write, so without an explicit flush the listing keeps
        // serving a status whose record is gone.
        self::assertNull($this->cachedStatusOfPage($recordRepository, 1), 'findByPid() served a deleted status');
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
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        // Comment uid 2 is itself a reply to root comment uid 1.
        $fields = ['content' => 'reply to a reply', 'parent_uid' => 2];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 'NEW1', $dataHandler);

        self::assertSame(1, $fields['parent_uid']);
    }

    #[Test]
    public function flattenNestedReplyDemotesToRootWhenParentWasDeleted(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        // Comment uid 3 is deleted, so findByUid() cannot resolve it.
        $fields = ['content' => 'orphaned reply', 'parent_uid' => 3];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 'NEW2', $dataHandler);

        self::assertSame(0, $fields['parent_uid']);
    }

    #[Test]
    public function flattenNestedReplyLeavesRootParentUnchanged(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        // Comment uid 1 is a root comment (parent_uid 0), so no redirection is needed.
        $fields = ['content' => 'reply to root', 'parent_uid' => 1];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 'NEW3', $dataHandler);

        self::assertSame(1, $fields['parent_uid']);
    }

    #[Test]
    public function fixNewCommentEntrySetsCurrentUserAsAuthorWhenNoneIsGiven(): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $fields = ['content' => 'comment from the form', 'parent_uid' => 0];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 'NEW4', $dataHandler);

        self::assertSame(1, $fields['author']);
    }

    #[Test]
    public function fixNewCommentEntryKeepsAuthorProvidedByProgrammaticWrite(): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $fields = ['content' => 'comment from the API', 'parent_uid' => 0, 'author' => 2];

        $this->createHook()->processDatamap_preProcessFieldArray($fields, Configuration::TABLE_COMMENT, 'NEW5', $dataHandler);

        self::assertSame(2, $fields['author']);
    }

    #[Test]
    public function fixNewCommentEntryTreatsAnEmptyAuthorAsNoAttribution(): void
    {
        // isset() would accept these as "an author was provided" and leave the comment authorless.
        foreach ([0, '0', ''] as $index => $emptyAuthor) {
            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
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
            ->with(self::callback(static function (CommentCreatedEvent $event): bool {
                return 'pages' === $event->getTable()
                    && 10 === $event->getRecordUid()
                    && 42 === $event->getCommentUid()
                    && 1 === $event->getAuthorUid();
            }));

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

    private function deleteStatus(int $uid): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $unused = null;
        $this->createHook()->processCmdmap_preProcess(
            'delete',
            self::STATUS_TABLE,
            $uid,
            $unused,
            $dataHandler,
            null,
        );
    }

    /**
     * The other cases mock the cache away; this one needs the real one, because the flush
     * is the thing under test.
     */
    private function deleteStatusWithRealCache(int $uid): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $unused = null;
        $hook = new DataHandlerHook(
            $this->get(CacheManager::class)->getCache(Configuration::CACHE_IDENTIFIER.'_cache'),
            $this->get(StatusChangeManager::class),
            $this->get(RecordRepository::class),
            $this->get(CommentRepository::class),
            $this->get(EventDispatcherInterface::class),
        );

        $hook->processCmdmap_preProcess('delete', self::STATUS_TABLE, $uid, $unused, $dataHandler, null);
    }

    private function cachedStatusOfPage(RecordRepository $recordRepository, int $uid): ?int
    {
        foreach ($recordRepository->findByPid('pages', 0) as $row) {
            if ((int) $row['uid'] === $uid) {
                return null === $row[Configuration::FIELD_STATUS] ? null : (int) $row[Configuration::FIELD_STATUS];
            }
        }

        return null;
    }

    private function statusOfPage(int $uid): ?int
    {
        $value = $this->getConnectionPool()->getConnectionForTable('pages')
            ->select([Configuration::FIELD_STATUS], 'pages', ['uid' => $uid])
            ->fetchOne();

        return null === $value || 0 === (int) $value ? null : (int) $value;
    }

    private function createHook(): DataHandlerHook
    {
        return new DataHandlerHook(
            $this->createMock(FrontendInterface::class),
            $this->get(StatusChangeManager::class),
            $this->get(RecordRepository::class),
            $this->get(CommentRepository::class),
            $this->get(EventDispatcherInterface::class),
        );
    }

    private function createHookWithDispatcher(EventDispatcherInterface $dispatcher): DataHandlerHook
    {
        return new DataHandlerHook(
            $this->createMock(FrontendInterface::class),
            $this->get(StatusChangeManager::class),
            $this->get(RecordRepository::class),
            $this->get(CommentRepository::class),
            $dispatcher,
        );
    }
}

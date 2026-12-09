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
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\EventDispatcher\EventDispatcher;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{CommentRepository, RecordRepository, RecordStateRepository};
use Xima\XimaTypo3ContentPlanner\Event\StatusChangeEvent;
use Xima\XimaTypo3ContentPlanner\Hooks\{DataHandlerHook, LiveStatusWriter};
use Xima\XimaTypo3ContentPlanner\Manager\{ContentPlannerFieldAuthorizer, StatusChangeManager, StatusDefaultManager};
use Xima\XimaTypo3ContentPlanner\Service\Notification\ContentChangeNotificationService;
use Xima\XimaTypo3ContentPlanner\Service\RecordStateService;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * Runs status writes through the real DataHandler: the side effects of a status change (comment
 * deletion, StatusChangeEvent, cascading reset) must only happen for writes the core authorized.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class DataHandlerHookStatusChangeTest extends AbstractFunctionalTestCase
{
    private const EDITOR = 3;
    private const PAGE_WITHOUT_STATUS = 12;
    private const EDITABLE_PAGE = 10;
    private const PROTECTED_PAGE = 11;

    /**
     * @var list<StatusChangeEvent>
     */
    private array $events = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__.'/../Manager/Fixtures/status.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/statuschange_be_users.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/statuschange_pages.csv');
        $this->enableExtensionFeature(Configuration::FEATURE_CLEAR_COMMENTS_ON_STATUS_RESET);
        $this->enableExtensionFeature(Configuration::FEATURE_RESET_CONTENT_ELEMENT_STATUS_ON_PAGE_RESET);
    }

    #[Test]
    public function rejectedStatusResetKeepsCommentsContentStatusAndEvent(): void
    {
        $this->loginBackendUser(self::EDITOR);

        $dataHandler = $this->saveStatus(self::PROTECTED_PAGE, '');

        self::assertNotSame([], $dataHandler->errorLog, 'the fixture must make the core refuse this write');
        self::assertSame(1, $this->statusOf('pages', self::PROTECTED_PAGE));
        self::assertSame(1, $this->stateStatusOf('pages', self::PROTECTED_PAGE), 'a rejected write must not change the state table');
        self::assertFalse($this->isCommentDeleted(2), 'the comment of a rejected reset must survive');
        self::assertSame(1, $this->statusOf('tt_content', 2), 'content elements must keep their status');
        self::assertSame([], $this->events, 'no listener may see a rejected change');
    }

    #[Test]
    public function rejectedStatusChangeDoesNotDispatchEvent(): void
    {
        $this->loginBackendUser(self::EDITOR);

        $dataHandler = $this->saveStatus(self::PROTECTED_PAGE, '2');

        self::assertNotSame([], $dataHandler->errorLog);
        self::assertSame(1, $this->statusOf('pages', self::PROTECTED_PAGE));
        self::assertSame([], $this->events);
    }

    #[Test]
    public function allowedStatusResetDeletesCommentsAndResetsContentStatus(): void
    {
        $this->loginBackendUser(self::EDITOR);

        $dataHandler = $this->saveStatus(self::EDITABLE_PAGE, '');

        self::assertSame([], $dataHandler->errorLog);
        self::assertNull($this->statusOf('pages', self::EDITABLE_PAGE));
        self::assertNull($this->stateStatusOf('pages', self::EDITABLE_PAGE));
        self::assertTrue($this->isCommentDeleted(1));
        self::assertFalse($this->isCommentDeleted(2), 'comments of other records stay untouched');
        self::assertNull($this->statusOf('tt_content', 1));
        self::assertSame(1, $this->statusOf('tt_content', 2), 'content elements of other pages stay untouched');
        self::assertCount(1, $this->events);
        self::assertNull($this->events[0]->getNewStatus());
    }

    #[Test]
    public function allowedStatusChangeDispatchesEventWithPreviousAndNewStatus(): void
    {
        $this->loginBackendUser(self::EDITOR);

        $dataHandler = $this->saveStatus(self::EDITABLE_PAGE, '2');

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame(2, $this->statusOf('pages', self::EDITABLE_PAGE));
        self::assertSame(2, $this->stateStatusOf('pages', self::EDITABLE_PAGE), 'the state table follows the column');
        self::assertSame(self::EDITOR, $this->get(RecordStateRepository::class)->find('pages', self::EDITABLE_PAGE)?->changedBy);
        self::assertCount(1, $this->events);
        $event = $this->events[0];
        self::assertSame('pages', $event->getTable());
        self::assertSame(self::EDITABLE_PAGE, $event->getUid());
        self::assertSame(1, $event->getPreviousStatus()?->getUid());
        self::assertSame(2, $event->getNewStatus()?->getUid());
        self::assertFalse($this->isCommentDeleted(1), 'a status change must not delete comments');
    }

    #[Test]
    public function resetOfARecordWithoutStatusHasNoSideEffects(): void
    {
        $this->loginBackendUser(self::EDITOR);

        $dataHandler = $this->saveStatus(self::PAGE_WITHOUT_STATUS, '');

        self::assertSame([], $dataHandler->errorLog);
        self::assertFalse($this->isCommentDeleted(3), 'nothing was written, so the comments stay');
        self::assertSame([], $this->events);
    }

    #[Test]
    public function writingTheSameStatusAgainHasNoSideEffects(): void
    {
        $this->loginBackendUser(self::EDITOR);

        $this->saveStatus(self::EDITABLE_PAGE, '1');

        self::assertSame([], $this->events);
        self::assertFalse($this->isCommentDeleted(1));
    }

    #[Test]
    public function rejectedWriteDoesNotLeakIntoALaterAllowedWrite(): void
    {
        $this->loginBackendUser(self::EDITOR);

        $this->saveStatus(self::PROTECTED_PAGE, '2');
        $this->saveStatus(self::EDITABLE_PAGE, '2');

        self::assertCount(1, $this->events);
        self::assertSame(self::EDITABLE_PAGE, $this->events[0]->getUid());
    }

    #[Test]
    public function deletingARecordRemovesItsStateRow(): void
    {
        $this->loginBackendUser();
        $this->saveStatus(self::EDITABLE_PAGE, '2');
        self::assertSame(2, $this->stateStatusOf('pages', self::EDITABLE_PAGE));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], ['pages' => [self::EDITABLE_PAGE => ['delete' => 1]]]);
        $dataHandler->process_cmdmap();

        self::assertSame([], $dataHandler->errorLog);
        self::assertNull($this->get(RecordStateRepository::class)->find('pages', self::EDITABLE_PAGE));
    }

    #[Test]
    public function aNewRecordWithStatusGetsItsStateRow(): void
    {
        $this->loginBackendUser();

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['pages' => ['NEW1' => ['pid' => 0, 'title' => 'New', Configuration::FIELD_STATUS => 2]]], []);
        $dataHandler->process_datamap();

        $uid = $dataHandler->substNEWwithIDs['NEW1'] ?? null;
        self::assertIsInt($uid);
        self::assertSame(2, $this->stateStatusOf('pages', $uid));
    }

    #[Test]
    public function undeletingARecordRestoresItsStateRow(): void
    {
        $this->loginBackendUser();
        $this->saveStatus(self::EDITABLE_PAGE, '2');
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], ['pages' => [self::EDITABLE_PAGE => ['delete' => 1]]]);
        $dataHandler->process_cmdmap();
        self::assertNull($this->stateStatusOf('pages', self::EDITABLE_PAGE));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], ['pages' => [self::EDITABLE_PAGE => ['undelete' => 1]]]);
        $dataHandler->process_cmdmap();

        // TYPO3 14 also tries to restore the deleted comments before the page and logs that, which is not under test here.
        self::assertSame(0, (int) $this->getConnectionPool()->getConnectionForTable('pages')
            ->select(['deleted'], 'pages', ['uid' => self::EDITABLE_PAGE])->fetchOne());
        self::assertSame(2, $this->stateStatusOf('pages', self::EDITABLE_PAGE));
    }

    private function saveStatus(int $pageUid, string $status): DataHandler
    {
        $dispatcher = $this->createMock(EventDispatcher::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event): object {
            if ($event instanceof StatusChangeEvent) {
                $this->events[] = $event;
            }

            return $event;
        });
        $manager = new StatusChangeManager(
            $dispatcher,
            $this->get(RecordRepository::class),
            $this->get(CommentRepository::class),
            $this->get(RecordStateService::class),
            new ContentPlannerFieldAuthorizer(),
        );
        GeneralUtility::addInstance(DataHandlerHook::class, new DataHandlerHook(
            $this->createMock(FrontendInterface::class),
            $manager,
            $this->get(RecordRepository::class),
            $this->get(CommentRepository::class),
            $this->get(EventDispatcherInterface::class),
            $this->get(StatusDefaultManager::class),
            $this->get(ContentChangeNotificationService::class),
            $this->get(LiveStatusWriter::class),
            $this->get(Context::class),
            $this->get(RecordStateService::class),
        ));

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['pages' => [$pageUid => [Configuration::FIELD_STATUS => $status]]], []);
        $dataHandler->process_datamap();

        return $dataHandler;
    }

    private function statusOf(string $table, int $uid): ?int
    {
        $value = $this->getConnectionPool()->getConnectionForTable($table)
            ->select([Configuration::FIELD_STATUS], $table, ['uid' => $uid])
            ->fetchOne();

        return null === $value || false === $value ? null : (int) $value;
    }

    private function stateStatusOf(string $table, int $uid): ?int
    {
        return $this->get(RecordStateRepository::class)->find($table, $uid)?->status;
    }

    private function isCommentDeleted(int $uid): bool
    {
        $queryBuilder = $this->getConnectionPool()->getQueryBuilderForTable(Configuration::TABLE_COMMENT);
        $queryBuilder->getRestrictions()->removeAll();
        $deleted = $queryBuilder->select('deleted')
            ->from(Configuration::TABLE_COMMENT)
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)))
            ->executeQuery()
            ->fetchOne();
        self::assertNotFalse($deleted, 'comment '.$uid.' must exist');

        return 1 === (int) $deleted;
    }
}

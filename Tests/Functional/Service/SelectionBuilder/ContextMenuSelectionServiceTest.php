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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Service\SelectionBuilder;

use PHPUnit\Framework\Attributes\Test;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Service\SelectionBuilder\ContextMenuSelectionService;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

use function sprintf;

/**
 * ContextMenuSelectionServiceTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class ContextMenuSelectionServiceTest extends AbstractFunctionalTestCase
{
    private ContextMenuSelectionService $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importSharedDataSet('status.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importSharedDataSet('comments.csv');
        $this->importSharedDataSet('folders.csv');
        $this->loginBackendUser();
        $this->setUpBackendRequest('record_edit', ['id' => 1]);
        $this->subject = $this->get(ContextMenuSelectionService::class);
    }

    #[Test]
    public function addHeaderItemToSelectionIsNoOp(): void
    {
        $entries = [];
        $entries = $this->subject->addHeaderItemToSelection($entries);

        self::assertSame([], $entries);
    }

    #[Test]
    public function generateSelectionReturnsContextMenuArrayForPageWithStatus(): void
    {
        $result = $this->subject->generateSelection('pages', 1);

        self::assertIsArray($result);
        // No header for context menu, but status items, reset and actions.
        self::assertArrayNotHasKey('header', $result);
        self::assertArrayHasKey('reset', $result);
        self::assertArrayHasKey('assignee', $result);
        self::assertArrayHasKey('comments', $result);
        $status = $this->entry($result, 1);
        self::assertSame('change', $status['callbackAction']);
        // color/icon are exposed so StatusItemProvider can pass them to context-menu-actions.js
        // for the optimistic status-header update.
        self::assertSame('blue', $status['color']);
        self::assertSame('flag', $status['icon']);
    }

    #[Test]
    public function generateSelectionKeepsTheCurrentStatusInTheListWithACheckInsteadOfItsFlag(): void
    {
        $result = $this->subject->generateSelection('pages', 1);

        self::assertIsArray($result);
        $current = $this->entry($result, 2);
        $other = $this->entry($result, 1);
        self::assertTrue($current['current']);
        self::assertSame('content-planner-circle-check', $current['iconIdentifier']);
        self::assertArrayNotHasKey('current', $other);
    }

    #[Test]
    public function getCurrentStatusTitleNamesTheStatusTheRecordHas(): void
    {
        self::assertSame('In Progress', $this->subject->getCurrentStatusTitle('pages', 1));
        self::assertNull($this->subject->getCurrentStatusTitle('pages', 2));
    }

    #[Test]
    public function getCurrentFolderStatusTitleNamesTheStatusTheFolderHas(): void
    {
        self::assertNotNull($this->subject->getCurrentFolderStatusTitle('1:/user_upload/'));
        self::assertNull($this->subject->getCurrentFolderStatusTitle('1:/no_status/'));
    }

    #[Test]
    public function addStatusResetItemToSelectionAddsResetEntry(): void
    {
        $entries = [];
        $entries = $this->subject->addStatusResetItemToSelection($entries, 'pages', 1);

        self::assertSame('reset', $entries['reset']['callbackAction']);
    }

    #[Test]
    public function addDividerItemToSelectionAddsDividerType(): void
    {
        $entries = [];
        $entries = $this->subject->addDividerItemToSelection($entries);

        self::assertSame(['type' => 'divider'], $entries['divider']);
    }

    #[Test]
    public function addAssigneeItemToSelectionAddsAssigneeWithCurrentAssignee(): void
    {
        $entries = [];
        $record = ['uid' => 1, Configuration::FIELD_ASSIGNEE => 1];
        $entries = $this->subject->addAssigneeItemToSelection($entries, $record, 'pages', 1);

        self::assertSame('assignee', $entries['assignee']['callbackAction']);
        self::assertSame(1, $entries['assignee']['currentAssignee']);
    }

    #[Test]
    public function addCommentsItemToSelectionAddsCommentsEntry(): void
    {
        $entries = [];
        $record = ['uid' => 1, Configuration::FIELD_COMMENTS => 1];
        $entries = $this->subject->addCommentsItemToSelection($entries, $record, 'pages', 1);

        self::assertSame('comments', $entries['comments']['callbackAction']);
    }

    #[Test]
    public function addFolderStatusResetItemToSelectionAddsResetEntry(): void
    {
        $entries = [];
        $entries = $this->subject->addFolderStatusResetItemToSelection($entries, '1:/user_upload/');

        self::assertSame('reset', $entries['reset']['callbackAction']);
    }

    #[Test]
    public function addCommentsTodoItemToSelectionSkipsWhenNoTodos(): void
    {
        $entries = [];
        $record = ['uid' => 1, Configuration::FIELD_COMMENTS => 0];
        $entries = $this->subject->addCommentsTodoItemToSelection($entries, $record, 'pages', 1);

        self::assertArrayNotHasKey('commentsTodo', $entries);
    }

    #[Test]
    public function addCommentsTodoItemToSelectionAddsEntryWithTodoCounts(): void
    {
        $entries = [];
        $record = ['uid' => 1, Configuration::FIELD_COMMENTS => 1];
        $entries = $this->subject->addCommentsTodoItemToSelection($entries, $record, 'pages', 1);

        self::assertSame('comments', $entries['commentsTodo']['callbackAction']);
        self::assertStringContainsString('1/3', $entries['commentsTodo']['label']);
    }

    #[Test]
    public function generateFolderSelectionReturnsContextMenuArrayForFolderWithStatus(): void
    {
        $result = $this->subject->generateFolderSelection('1:/user_upload/');

        self::assertIsArray($result);
        self::assertArrayNotHasKey('header', $result);
        self::assertArrayHasKey('reset', $result);
        self::assertArrayHasKey('assignee', $result);
        self::assertArrayHasKey('comments', $result);
        // Current status is uid 2: it stays in the list, marked as the current one.
        self::assertArrayHasKey('1', $result);
        self::assertArrayHasKey('3', $result);
        self::assertTrue($result[2]['current']);
        self::assertArrayNotHasKey('current', $result[1]);
        self::assertSame('blue', $result[1]['color']);
        self::assertSame('flag', $result[1]['icon']);
    }

    #[Test]
    public function generateFolderSelectionOmitsAdditionalActionsForFolderWithoutStatus(): void
    {
        $result = $this->subject->generateFolderSelection('1:/no_status/');

        self::assertIsArray($result);
        self::assertArrayNotHasKey('reset', $result);
        self::assertArrayNotHasKey('assignee', $result);
        self::assertArrayNotHasKey('comments', $result);
        self::assertArrayHasKey('1', $result);
        self::assertArrayHasKey('2', $result);
        self::assertArrayHasKey('3', $result);
    }

    #[Test]
    public function generateFolderSelectionHandlesUnknownFolderGracefully(): void
    {
        $result = $this->subject->generateFolderSelection('1:/does-not-exist/');

        self::assertIsArray($result);
        self::assertArrayNotHasKey('reset', $result);
        self::assertArrayNotHasKey('assignee', $result);
        self::assertArrayNotHasKey('comments', $result);
        self::assertArrayHasKey('1', $result);
    }

    /**
     * Status uids are numeric keys, which PHP stores as integers although the selection is typed with string keys.
     *
     * @param array<string, mixed> $selection
     *
     * @return array<string, mixed>
     */
    private function entry(array $selection, int $statusUid): array
    {
        foreach ($selection as $key => $entry) {
            if ((int) $key === $statusUid) {
                self::assertIsArray($entry);

                return $entry;
            }
        }

        self::fail(sprintf('The selection has no entry for status %d.', $statusUid));
    }
}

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
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * Saves a tracked record with a value in the inline comments field. The core writes the
 * foreign keys of the listed comments itself, bypassing the comment hooks, so the hook has to
 * filter the list before that happens.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class DataHandlerHookInlineCommentsTest extends AbstractFunctionalTestCase
{
    private const ADMIN = 1;
    private const COMMENTER = 3;
    private const EDITOR_OF_BOTH_PAGES = 4;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__.'/Fixtures/datamap_be_users.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/inline_pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/inline_comments.csv');
    }

    /**
     * @return array<string, array{int}>
     */
    public static function users(): array
    {
        return [
            'commenter' => [self::COMMENTER],
            'admin' => [self::ADMIN],
        ];
    }

    #[Test]
    #[DataProvider('users')]
    public function commentOfAnotherRecordIsNotAttached(int $user): void
    {
        $this->loginBackendUser($user);

        $this->save(['pages' => [10 => [Configuration::FIELD_COMMENTS => '2']]]);

        $comment = $this->comment(2);
        self::assertSame(20, (int) $comment['foreign_uid']);
        self::assertSame('pages', $comment['foreign_table']);
    }

    #[Test]
    #[DataProvider('users')]
    public function commentOfAnotherRecordIsNotAttachedAlongsideOwnOnes(int $user): void
    {
        $this->loginBackendUser($user);

        $this->save(['pages' => [10 => [Configuration::FIELD_COMMENTS => '1,2']]]);

        self::assertSame(10, (int) $this->comment(1)['foreign_uid']);
        self::assertSame(20, (int) $this->comment(2)['foreign_uid']);
    }

    #[Test]
    public function commentWithTablePrefixIsNotAttached(): void
    {
        $this->loginBackendUser(self::COMMENTER);

        $this->save(['pages' => [10 => [Configuration::FIELD_COMMENTS => Configuration::TABLE_COMMENT.'_2']]]);

        self::assertSame(20, (int) $this->comment(2)['foreign_uid']);
    }

    #[Test]
    public function ownCommentWithTablePrefixCountsTowardsTheStoredCommentCount(): void
    {
        $this->loginBackendUser(self::COMMENTER);

        // A dropped own comment changes no row, only the stored count would come out too low
        $this->save([
            'pages' => [10 => [Configuration::FIELD_COMMENTS => Configuration::TABLE_COMMENT.'_1,NEW1']],
            Configuration::TABLE_COMMENT => ['NEW1' => ['pid' => 10, 'content' => 'Added inline']],
        ]);

        self::assertSame(2, (int) $this->page(10)[Configuration::FIELD_COMMENTS]);
    }

    #[Test]
    public function commentOfAnotherRecordIsNotAttachedThroughAPasteUpdate(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/inline_be_users.csv');
        $this->loginBackendUser(self::EDITOR_OF_BOTH_PAGES);

        // The core handles the update of a paste command with a flagged nested DataHandler
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], ['pages' => [10 => ['copy' => [
            'action' => 'paste',
            'target' => 20,
            'update' => [Configuration::FIELD_COMMENTS => '2'],
        ]]]]);
        $dataHandler->process_cmdmap();

        self::assertArrayHasKey(10, $dataHandler->copyMappingArray_merged['pages'] ?? [], 'the page must have been copied');
        self::assertSame([], $dataHandler->errorLog);
        self::assertSame(20, (int) $this->comment(2)['foreign_uid']);
    }

    #[Test]
    public function commentOfAnotherRecordIsNotAttachedToANewRecord(): void
    {
        $this->loginBackendUser(self::ADMIN);

        $dataHandler = $this->save(['pages' => ['NEW1' => [
            'pid' => 10,
            'title' => 'New page',
            Configuration::FIELD_COMMENTS => '2',
        ]]]);

        self::assertArrayHasKey('NEW1', $dataHandler->substNEWwithIDs);
        self::assertSame(20, (int) $this->comment(2)['foreign_uid']);
    }

    #[Test]
    #[DataProvider('users')]
    public function ownCommentsStayAttached(int $user): void
    {
        $this->loginBackendUser($user);

        $this->save(['pages' => [10 => ['title' => 'Touched', Configuration::FIELD_COMMENTS => '1']]]);

        $comment = $this->comment(1);
        self::assertSame(10, (int) $comment['foreign_uid']);
        self::assertSame('pages', $comment['foreign_table']);
    }

    #[Test]
    #[DataProvider('users')]
    public function newCommentFromTheInlineFormIsAttached(int $user): void
    {
        $this->loginBackendUser($user);

        $dataHandler = $this->save([
            'pages' => [10 => [Configuration::FIELD_COMMENTS => '1,NEW1']],
            Configuration::TABLE_COMMENT => ['NEW1' => ['pid' => 10, 'content' => 'Added inline']],
        ]);

        $comment = $this->comment((int) $dataHandler->substNEWwithIDs['NEW1']);
        self::assertSame(10, (int) $comment['foreign_uid']);
        self::assertSame('pages', $comment['foreign_table']);
        self::assertSame(10, (int) $this->comment(1)['foreign_uid']);
    }

    #[Test]
    public function rejectedCommentsDoNotResetTheStoredCommentCount(): void
    {
        $this->loginBackendUser(self::COMMENTER);

        $this->save(['pages' => [10 => [Configuration::FIELD_COMMENTS => '2']]]);

        self::assertSame(1, (int) $this->page(10)[Configuration::FIELD_COMMENTS]);
    }

    #[Test]
    public function copiedPageKeepsItsCopiedComments(): void
    {
        $this->loginBackendUser(self::ADMIN);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], ['pages' => [10 => ['copy' => 20]]]);
        $dataHandler->process_cmdmap();

        $newUid = (int) $dataHandler->copyMappingArray_merged['pages'][10];
        $copiedComments = $this->getConnectionPool()->getConnectionForTable(Configuration::TABLE_COMMENT)
            ->count('*', Configuration::TABLE_COMMENT, ['foreign_uid' => $newUid, 'foreign_table' => 'pages']);
        self::assertSame(1, $copiedComments);
        self::assertSame(1, (int) $this->page($newUid)[Configuration::FIELD_COMMENTS]);
    }

    /**
     * @return array<string, mixed>
     */
    private function page(int $uid): array
    {
        $row = $this->getConnectionPool()->getConnectionForTable('pages')
            ->executeQuery('SELECT * FROM pages WHERE uid = ?', [$uid])
            ->fetchAssociative();
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @param array<string, array<string|int, array<string, mixed>>> $datamap
     */
    private function save(array $datamap): DataHandler
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($datamap, []);
        $dataHandler->process_datamap();

        return $dataHandler;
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

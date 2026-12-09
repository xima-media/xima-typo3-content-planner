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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Repository;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Context\{Context, DateTimeAspect};
use TYPO3\CMS\Core\Database\ConnectionPool;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\RecordState;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{FolderStatusRepository, RecordStateRepository};
use Xima\XimaTypo3ContentPlanner\Service\RecordStateService;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * FolderStatusRepositoryTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class FolderStatusRepositoryTest extends AbstractFunctionalTestCase
{
    private FolderStatusRepository $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableExtensionFeature('enableFilelistSupport');
        $this->importCSVDataSet(__DIR__.'/Fixtures/folders.csv');
        $this->subject = $this->get(FolderStatusRepository::class);
    }

    #[Test]
    public function findByCombinedIdentifierReturnsMatchingRecord(): void
    {
        $result = $this->subject->findByCombinedIdentifier('1:/user_upload/');

        self::assertIsArray($result);
        self::assertSame(1, (int) $result['uid']);
        self::assertSame(2, (int) $result['tx_ximatypo3contentplanner_status']);
    }

    #[Test]
    public function findByCombinedIdentifierReturnsFalseForUnknownIdentifier(): void
    {
        self::assertFalse($this->subject->findByCombinedIdentifier('1:/nonexistent/'));
    }

    #[Test]
    public function findByCombinedIdentifierReturnsFalseForInvalidIdentifier(): void
    {
        self::assertFalse($this->subject->findByCombinedIdentifier('no-colon'));
    }

    #[Test]
    public function findByCombinedIdentifierIgnoresDeletedRecords(): void
    {
        self::assertFalse($this->subject->findByCombinedIdentifier('1:/deleted_folder/'));
    }

    #[Test]
    public function findByCombinedIdentifiersBatchResolvesMultipleFolders(): void
    {
        $result = $this->subject->findByCombinedIdentifiers([
            '1:/user_upload/',
            '1:/user_upload/sub/',
            '1:/deleted_folder/',
            '1:/nonexistent/',
        ]);

        self::assertArrayHasKey('1:/user_upload/', $result);
        self::assertArrayHasKey('1:/user_upload/sub/', $result);
        self::assertArrayNotHasKey('1:/deleted_folder/', $result);
        self::assertArrayNotHasKey('1:/nonexistent/', $result);
        self::assertSame(2, (int) $result['1:/user_upload/']['tx_ximatypo3contentplanner_status']);
        self::assertSame(3, (int) $result['1:/user_upload/sub/']['tx_ximatypo3contentplanner_status']);
    }

    #[Test]
    public function findByCombinedIdentifiersReturnsEmptyArrayForNoInput(): void
    {
        self::assertSame([], $this->subject->findByCombinedIdentifiers([]));
    }

    #[Test]
    public function findByUidReturnsMatchingRecord(): void
    {
        $result = $this->subject->findByUid(2);

        self::assertIsArray($result);
        self::assertSame('/user_upload/sub/', $result['folder_identifier']);
    }

    #[Test]
    public function findByUidReturnsFalseForUnknownUid(): void
    {
        self::assertFalse($this->subject->findByUid(999));
    }

    #[Test]
    public function findByUidIgnoresDeletedRecords(): void
    {
        self::assertFalse($this->subject->findByUid(3));
    }

    #[Test]
    public function createInsertsNewRecordAndReturnsUid(): void
    {
        $uid = $this->subject->create('1:/new_folder/', 2, 1);

        self::assertGreaterThan(0, $uid);
        $record = $this->subject->findByUid($uid);
        self::assertIsArray($record);
        self::assertSame('/new_folder/', $record['folder_identifier']);
        self::assertSame(2, (int) $record['tx_ximatypo3contentplanner_status']);
        self::assertSame(1, (int) $record['tx_ximatypo3contentplanner_assignee']);
    }

    #[Test]
    public function createAndUpdateStatusStampTheTimeFromTheDateAspect(): void
    {
        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new DateTimeImmutable('@1700000000')));

        $uid = $this->subject->create('1:/stamped/', 2);
        $created = $this->subject->findByUid($uid);
        self::assertIsArray($created);
        self::assertSame(1700000000, (int) $created['crdate']);
        self::assertSame(1700000000, (int) $created['tstamp']);

        $this->get(Context::class)->setAspect('date', new DateTimeAspect(new DateTimeImmutable('@1700000500')));
        $this->subject->updateStatus($uid, 3);
        $updated = $this->subject->findByUid($uid);
        self::assertIsArray($updated);
        self::assertSame(1700000500, (int) $updated['tstamp']);
        self::assertSame(1700000000, (int) $updated['crdate']);
    }

    #[Test]
    public function createThrowsForInvalidCombinedIdentifier(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->subject->create('invalid', 2, null);
    }

    #[Test]
    public function createOrUpdateUpdatesExistingRecord(): void
    {
        $uid = $this->subject->createOrUpdate('1:/user_upload/', 3, 5);

        self::assertSame(1, $uid);
        $record = $this->subject->findByUid(1);
        self::assertIsArray($record);
        self::assertSame(3, (int) $record['tx_ximatypo3contentplanner_status']);
        self::assertSame(5, (int) $record['tx_ximatypo3contentplanner_assignee']);
    }

    #[Test]
    public function createOrUpdateCreatesWhenNotExisting(): void
    {
        $uid = $this->subject->createOrUpdate('1:/fresh/', 2);

        self::assertGreaterThan(0, $uid);
        self::assertNotSame(1, $uid);
    }

    #[Test]
    public function updateStatusChangesStatusOnly(): void
    {
        $this->subject->updateStatus(1, 1);

        $record = $this->subject->findByUid(1);
        self::assertIsArray($record);
        self::assertSame(1, (int) $record['tx_ximatypo3contentplanner_status']);
        // Assignee unchanged (default false skips set).
        self::assertSame(1, (int) $record['tx_ximatypo3contentplanner_assignee']);
    }

    #[Test]
    public function updateStatusUpdatesAssigneeWhenProvided(): void
    {
        $this->subject->updateStatus(1, 1, 7);

        $record = $this->subject->findByUid(1);
        self::assertIsArray($record);
        self::assertSame(7, (int) $record['tx_ximatypo3contentplanner_assignee']);
    }

    #[Test]
    public function createOrUpdateWritesTheStateRow(): void
    {
        $uid = $this->subject->createOrUpdate('1:/fresh/', 2, 5);

        $state = $this->get(RecordStateRepository::class)->find(Configuration::TABLE_FOLDER, $uid);
        self::assertNotNull($state);
        self::assertSame(2, $state->status);
        self::assertSame(5, $state->assignee);
    }

    #[Test]
    public function resettingTheStatusRemovesTheStateRow(): void
    {
        $uid = $this->subject->createOrUpdate('1:/fresh/', 2);
        $this->subject->createOrUpdate('1:/fresh/', null, null);

        self::assertNull($this->get(RecordStateRepository::class)->find(Configuration::TABLE_FOLDER, $uid));
    }

    #[Test]
    public function readersTakeStatusFromTheStateTableAndNotFromTheCache(): void
    {
        $uid = $this->subject->createOrUpdate('1:/fresh/', 2);
        // Fills the cache with the merged row.
        self::assertSame(2, (int) ($this->subject->findByCombinedIdentifier('1:/fresh/')['tx_ximatypo3contentplanner_status'] ?? 0));

        $this->subject->updateStatus($uid, 3);

        self::assertSame(3, (int) ($this->subject->findByCombinedIdentifier('1:/fresh/')['tx_ximatypo3contentplanner_status'] ?? 0));
        self::assertSame(3, (int) ($this->subject->findByCombinedIdentifiers(['1:/fresh/'])['1:/fresh/']['tx_ximatypo3contentplanner_status'] ?? 0));
        self::assertSame(3, (int) ($this->subject->findByUid($uid)['tx_ximatypo3contentplanner_status'] ?? 0));
    }

    #[Test]
    public function writesThroughTheStateServiceAreVisibleDespiteAWarmCache(): void
    {
        $uid = $this->subject->createOrUpdate('1:/fresh/', 2);
        self::assertSame(2, (int) ($this->subject->findByCombinedIdentifier('1:/fresh/')['tx_ximatypo3contentplanner_status'] ?? 0));

        $this->get(RecordStateService::class)->write(Configuration::TABLE_FOLDER, $uid, 3);

        self::assertSame(3, (int) ($this->subject->findByCombinedIdentifier('1:/fresh/')['tx_ximatypo3contentplanner_status'] ?? 0));
    }

    #[Test]
    public function stateWinsOverTheLegacyColumns(): void
    {
        $this->get(RecordStateRepository::class)->save(new RecordState(Configuration::TABLE_FOLDER, 1, 4, 9));

        $record = $this->subject->findByUid(1);
        self::assertIsArray($record);
        self::assertSame(4, (int) $record['tx_ximatypo3contentplanner_status']);
        self::assertSame(9, (int) $record['tx_ximatypo3contentplanner_assignee']);
    }

    #[Test]
    public function updateCommentsCountSetsCount(): void
    {
        $this->subject->updateCommentsCount(1, 9);

        $record = $this->subject->findByUid(1);
        self::assertIsArray($record);
        self::assertSame(9, (int) $record['tx_ximatypo3contentplanner_comments']);
    }

    #[Test]
    public function getCombinedIdentifierBuildsExpectedString(): void
    {
        self::assertSame('1:/user_upload/', $this->subject->getCombinedIdentifier(1, '/user_upload/'));
    }

    #[Test]
    public function findSubfoldersWithStatusReturnsEmptyForUnknownStorage(): void
    {
        self::assertSame([], $this->subject->findSubfoldersWithStatus('99:/missing/'));
    }

    #[Test]
    public function getAllSubfoldersReturnsEmptyForUnknownStorage(): void
    {
        self::assertSame([], $this->subject->getAllSubfolders('99:/missing/'));
    }

    #[Test]
    public function findByCombinedIdentifierReturnsCachedResultOnSecondCall(): void
    {
        $first = $this->subject->findByCombinedIdentifier('1:/user_upload/');
        $second = $this->subject->findByCombinedIdentifier('1:/user_upload/');

        self::assertSame($first, $second);
    }

    #[Test]
    public function findByCombinedIdentifiersReturnsCachedResultOnSecondCall(): void
    {
        $identifiers = ['1:/user_upload/', '1:/user_upload/sub/'];

        $first = $this->subject->findByCombinedIdentifiers($identifiers);
        $second = $this->subject->findByCombinedIdentifiers($identifiers);

        self::assertSame($first, $second);
    }

    #[Test]
    public function updateStatusInvalidatesCacheForCombinedIdentifier(): void
    {
        $cached = $this->subject->findByCombinedIdentifier('1:/user_upload/');
        self::assertIsArray($cached);
        self::assertSame(2, (int) $cached['tx_ximatypo3contentplanner_status']);

        $this->subject->updateStatus(1, 4);

        $fresh = $this->subject->findByCombinedIdentifier('1:/user_upload/');
        self::assertIsArray($fresh);
        self::assertSame(4, (int) $fresh['tx_ximatypo3contentplanner_status']);
    }

    #[Test]
    public function updateCommentsCountInvalidatesCacheForCombinedIdentifier(): void
    {
        $this->subject->findByCombinedIdentifier('1:/user_upload/');

        $this->subject->updateCommentsCount(1, 42);

        $fresh = $this->subject->findByCombinedIdentifier('1:/user_upload/');
        self::assertIsArray($fresh);
        self::assertSame(42, (int) $fresh['tx_ximatypo3contentplanner_comments']);
    }

    #[Test]
    public function createOrUpdateInvalidatesCacheForCombinedIdentifier(): void
    {
        $this->subject->findByCombinedIdentifier('1:/user_upload/');

        $this->subject->createOrUpdate('1:/user_upload/', 4, 9);

        $fresh = $this->subject->findByCombinedIdentifier('1:/user_upload/');
        self::assertIsArray($fresh);
        self::assertSame(4, (int) $fresh['tx_ximatypo3contentplanner_status']);
        self::assertSame(9, (int) $fresh['tx_ximatypo3contentplanner_assignee']);
    }

    #[Test]
    public function writingFolderStatusDoesNotInvalidateCacheOfOtherStorage(): void
    {
        // Folder in storage 2 is cached first...
        $this->subject->create('2:/other_storage/', 1);
        $cachedOther = $this->subject->findByCombinedIdentifier('2:/other_storage/');
        self::assertIsArray($cachedOther);

        // ...then a write happens against storage 1 only.
        $this->subject->updateStatus(1, 4);

        // Bypass the repository and mutate storage 2 directly, so a stale cache read is
        // detectable: if the storage-1 write had (incorrectly) flushed storage 2 as well,
        // the next call below would observe this raw change instead of the cached value.
        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tx_ximatypo3contentplanner_folder');
        $connection->update(
            'tx_ximatypo3contentplanner_folder',
            ['tx_ximatypo3contentplanner_status' => 99],
            ['storage_uid' => 2, 'folder_identifier' => '/other_storage/'],
        );

        $stillCached = $this->subject->findByCombinedIdentifier('2:/other_storage/');
        self::assertSame($cachedOther, $stillCached);
    }

    #[Test]
    public function staleCacheWriteAfterConcurrentInvalidationDoesNotResurrectOldRow(): void
    {
        $combinedIdentifier = '1:/user_upload/';

        // Compute the cache identifier a concurrent reader would have used had its DB fetch
        // (returning the still-current row) started before any write below, i.e. at the
        // storage's generation as it stands right now.
        $cacheIdentifierFor = new ReflectionMethod(FolderStatusRepository::class, 'cacheIdentifierFor');
        $staleCacheIdentifier = $cacheIdentifierFor->invoke($this->subject, $combinedIdentifier, 1);

        // A write to the same storage happens first: it updates the row, flushes the storage
        // tag, and (with the fix) advances the storage's generation counter.
        $this->subject->updateStatus(1, 4);

        // The concurrent reader's set() call only lands now, after the write already flushed
        // the storage. It writes the row it fetched *before* the write (now stale) under the
        // identifier it computed back then.
        $cache = $this->get(CacheManager::class)->getCache('ximatypo3contentplanner_cache');
        $staleRow = [
            'uid' => 1,
            'storage_uid' => 1,
            'tx_ximatypo3contentplanner_status' => 2,
        ];
        $cache->set($staleCacheIdentifier, $staleRow, [
            'tx_ximatypo3contentplanner_folder_1',
            'tx_ximatypo3contentplanner_folder__storage__1',
        ]);

        // A subsequent read must not be served the resurrected stale row: the generation
        // guard makes it compute a different identifier, so it misses and re-queries the
        // database, observing the fresh value written above.
        $fresh = $this->subject->findByCombinedIdentifier($combinedIdentifier);
        self::assertIsArray($fresh);
        self::assertSame(4, (int) $fresh['tx_ximatypo3contentplanner_status']);
    }

    #[Test]
    public function staleCacheWriteAfterASecondConcurrentInvalidationDoesNotResurrectOldRow(): void
    {
        $combinedIdentifier = '1:/user_upload/';

        // One invalidation already happened before this test's "reader" even starts, so the
        // storage's generation counter is not at its just-created default anymore - this is
        // what distinguishes this test from staleCacheWriteAfterConcurrentInvalidationDoesNotResurrectOldRow()
        // above, and is exactly the scenario a counter that resets on every flushByTags() call
        // gets wrong: it would land back on the same value as before this method ran.
        $this->subject->updateStatus(1, 1);

        $cacheIdentifierFor = new ReflectionMethod(FolderStatusRepository::class, 'cacheIdentifierFor');
        $staleCacheIdentifier = $cacheIdentifierFor->invoke($this->subject, $combinedIdentifier, 1);

        // A second write to the same storage happens next.
        $this->subject->updateStatus(1, 4);

        // The concurrent reader's set() call only lands now, writing the row it fetched before
        // either write (now stale) under the identifier it computed back then.
        $cache = $this->get(CacheManager::class)->getCache('ximatypo3contentplanner_cache');
        $staleRow = [
            'uid' => 1,
            'storage_uid' => 1,
            'tx_ximatypo3contentplanner_status' => 2,
        ];
        $cache->set($staleCacheIdentifier, $staleRow, [
            'tx_ximatypo3contentplanner_folder_1',
            'tx_ximatypo3contentplanner_folder__storage__1',
        ]);

        // A subsequent read must not be served the resurrected stale row, even though it is
        // the *second* invalidation the generation guard had to see off.
        $fresh = $this->subject->findByCombinedIdentifier($combinedIdentifier);
        self::assertIsArray($fresh);
        self::assertSame(4, (int) $fresh['tx_ximatypo3contentplanner_status']);
    }
}

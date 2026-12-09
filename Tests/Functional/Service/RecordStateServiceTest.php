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
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\RecordState;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\RecordStateRepository;
use Xima\XimaTypo3ContentPlanner\Service\RecordStateService;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * RecordStateServiceTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class RecordStateServiceTest extends AbstractFunctionalTestCase
{
    protected bool $migrateLegacyStateAfterImport = false;
    private RecordStateService $subject;
    private RecordStateRepository $states;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__.'/../Manager/Fixtures/status.csv');
        $this->importCSVDataSet(__DIR__.'/../Manager/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/../Manager/Fixtures/tt_content.csv');
        $this->loginBackendUser();
        $this->subject = $this->get(RecordStateService::class);
        $this->states = $this->get(RecordStateRepository::class);
    }

    #[Test]
    public function writeStoresStatusAndAssigneeInColumnsAndStateRow(): void
    {
        $this->subject->write('pages', 1, 2, 7);

        self::assertSame(2, $this->column('pages', 1, Configuration::FIELD_STATUS));
        self::assertSame(7, $this->column('pages', 1, Configuration::FIELD_ASSIGNEE));
        $state = $this->states->find('pages', 1);
        self::assertNotNull($state);
        self::assertSame(2, $state->status);
        self::assertSame(7, $state->assignee);
        $userId = $this->currentBackendUser()->getUserId();
        self::assertGreaterThan(0, $userId);
        self::assertSame($userId, $state->changedBy);
        self::assertSame($userId, $state->assignedBy);
        self::assertGreaterThan(0, $state->changedAt);
    }

    #[Test]
    public function writeWithoutAssigneeLeavesTheAssignedStampsEmpty(): void
    {
        $this->subject->write('pages', 1, 2);

        $state = $this->states->find('pages', 1);
        self::assertNotNull($state);
        self::assertSame(0, $state->assignedAt);
        self::assertSame(0, $state->assignedBy);
    }

    #[Test]
    public function writeWithoutAssigneeKeepsTheCurrentAssignee(): void
    {
        $this->subject->write('pages', 2, 2);

        self::assertSame(5, $this->states->find('pages', 2)?->assignee);
    }

    #[Test]
    public function writeWithNullAssigneeClearsIt(): void
    {
        $this->subject->write('pages', 2, 2, null);

        self::assertNull($this->states->find('pages', 2)?->assignee);
    }

    #[Test]
    public function writeKeepsStampsOfValuesThatDidNotChange(): void
    {
        $this->states->save(new RecordState('pages', 2, 1, 5, 100, 8, 200, 9));

        $this->subject->write('pages', 2, 2);

        $state = $this->states->find('pages', 2);
        self::assertNotNull($state);
        self::assertSame($this->currentBackendUser()->getUserId(), $state->changedBy);
        self::assertGreaterThan(100, $state->changedAt);
        self::assertSame(200, $state->assignedAt);
        self::assertSame(9, $state->assignedBy);
    }

    #[Test]
    public function writeWithoutStatusAndAssigneeRemovesTheRow(): void
    {
        $this->subject->write('pages', 2, 2, 5);
        $this->subject->write('pages', 2, null, null);

        self::assertNull($this->states->find('pages', 2));
    }

    #[Test]
    public function writeCoversHiddenRecords(): void
    {
        $this->subject->write('pages', 4, 2);

        self::assertSame(2, $this->states->find('pages', 4)?->status);
    }

    #[Test]
    public function mirrorTakesOverTheColumnsTheDataHandlerWrote(): void
    {
        $this->subject->mirror('pages', 2, [Configuration::FIELD_STATUS => 1]);

        $state = $this->states->find('pages', 2);
        self::assertNotNull($state);
        self::assertSame(1, $state->status);
        self::assertSame(5, $state->assignee);
    }

    #[Test]
    public function syncRestoresTheRowOfARecordThatHasStatusInItsColumns(): void
    {
        $this->subject->sync('pages', 2);

        $state = $this->states->find('pages', 2);
        self::assertSame(1, $state?->status);
    }

    #[Test]
    public function writeToATableThatIsNotRegisteredKeepsTheStateRow(): void
    {
        $this->states->save(new RecordState('tx_unregistered', 1, 2));

        $this->subject->sync('tx_unregistered', 1);

        self::assertNotNull($this->states->find('tx_unregistered', 1));
    }

    #[Test]
    public function mirrorIgnoresWritesWithoutStatusOrAssignee(): void
    {
        $this->subject->mirror('pages', 2, ['title' => 'New']);

        self::assertNull($this->states->find('pages', 2));
    }

    #[Test]
    public function clearStatusClearsAllStatusForTable(): void
    {
        $this->subject->clearStatus('tt_content');

        foreach ([1, 2] as $uid) {
            self::assertNull($this->column('tt_content', $uid, Configuration::FIELD_STATUS));
        }
    }

    #[Test]
    public function clearStatusReachesHiddenAndExpiredRecords(): void
    {
        $this->subject->write('pages', 4, 2);
        $this->subject->write('pages', 5, 2);

        $this->subject->clearStatus('pages', status: 2);

        self::assertNull($this->column('pages', 4, Configuration::FIELD_STATUS));
        self::assertNull($this->column('pages', 5, Configuration::FIELD_STATUS));
        self::assertNull($this->states->find('pages', 4)?->status);
    }

    #[Test]
    public function clearStatusClearsOnlyMatchingPid(): void
    {
        $this->subject->clearStatus('tt_content', pid: 2);

        self::assertNull($this->column('tt_content', 1, Configuration::FIELD_STATUS));
        self::assertNull($this->column('tt_content', 2, Configuration::FIELD_STATUS));
        self::assertSame(1, $this->column('pages', 2, Configuration::FIELD_STATUS));
    }

    #[Test]
    public function clearStatusClearsOnlyMatchingStatus(): void
    {
        $this->subject->clearStatus('tt_content', status: 1);

        self::assertNull($this->column('tt_content', 1, Configuration::FIELD_STATUS));
        self::assertSame(2, $this->column('tt_content', 2, Configuration::FIELD_STATUS));
    }

    #[Test]
    public function clearStatusKeepsTheAssigneeInTheStateRow(): void
    {
        $this->subject->write('pages', 2, 2, 5);

        $this->subject->clearStatus('pages', status: 2);

        $state = $this->states->find('pages', 2);
        self::assertNotNull($state);
        self::assertNull($state->status);
        self::assertSame(5, $state->assignee);
    }

    #[Test]
    public function clearStatusRemovesTheRowOfAnUnassignedRecord(): void
    {
        $this->subject->write('tt_content', 1, 1, null);

        $this->subject->clearStatus('tt_content');

        self::assertNull($this->states->find('tt_content', 1));
    }

    #[Test]
    public function forgetRemovesTheRow(): void
    {
        $this->subject->write('pages', 2, 2);

        $this->subject->forget('pages', 2);

        self::assertNull($this->states->find('pages', 2));
    }

    private function column(string $table, int $uid, string $field): ?int
    {
        $value = $this->getConnectionPool()->getConnectionForTable($table)
            ->select([$field], $table, ['uid' => $uid])
            ->fetchOne();

        return false === $value || null === $value ? null : (int) $value;
    }
}

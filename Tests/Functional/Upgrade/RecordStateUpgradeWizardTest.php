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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Upgrade;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\RecordState;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\RecordStateRepository;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;
use Xima\XimaTypo3ContentPlanner\Upgrade\RecordStateUpgradeWizard;

/**
 * RecordStateUpgradeWizardTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class RecordStateUpgradeWizardTest extends AbstractFunctionalTestCase
{
    protected bool $migrateLegacyStateAfterImport = false;

    private RecordStateUpgradeWizard $subject;
    private RecordStateRepository $states;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableExtensionFeature('enableContentElementSupport');
        $this->enableExtensionFeature('enableFilelistSupport');
        $this->importCSVDataSet(__DIR__.'/Fixtures/legacy_state.csv');
        $this->subject = $this->get(RecordStateUpgradeWizard::class);
        $this->states = $this->get(RecordStateRepository::class);
    }

    #[Test]
    public function updateIsNecessaryWhileRecordsAreMissingInTheStateTable(): void
    {
        self::assertTrue($this->subject->updateNecessary());
    }

    #[Test]
    public function updateIsNecessaryBeforeTheStateTableExists(): void
    {
        $table = 'tx_ximatypo3contentplanner_record_state';
        $schemaManager = $this->get(ConnectionPool::class)->getConnectionForTable($table)->createSchemaManager();
        $schemaManager->renameTable($table, 'state_hidden');

        try {
            self::assertTrue($this->subject->updateNecessary());
        } finally {
            $schemaManager->renameTable('state_hidden', $table);
        }
    }

    #[Test]
    public function executeCopiesStatusAndAssigneeOfLivePagesWithTheirStamps(): void
    {
        $this->subject->executeUpdate();

        $state = $this->states->find('pages', 1);
        self::assertNotNull($state);
        self::assertSame(2, $state->status);
        self::assertSame(5, $state->assignee);
        self::assertSame(1100, $state->changedAt);
        self::assertSame(0, $state->changedBy);
        self::assertSame(1100, $state->assignedAt);
        self::assertSame(0, $state->assignedBy);
    }

    #[Test]
    public function executeLeavesStampsEmptyForValuesThatAreNotSet(): void
    {
        $this->subject->executeUpdate();

        $state = $this->states->find('pages', 2);
        self::assertNotNull($state);
        self::assertNull($state->status);
        self::assertSame(6, $state->assignee);
        self::assertSame(0, $state->changedAt);
        self::assertSame(1200, $state->assignedAt);
    }

    #[Test]
    public function executeSkipsRecordsWithoutStatusAndAssignee(): void
    {
        $this->subject->executeUpdate();

        self::assertNull($this->states->find('pages', 3), 'only comments');
        self::assertNull($this->states->find('pages', 6));
    }

    #[Test]
    public function executeSkipsDeletedRecordsAndWorkspaceVersions(): void
    {
        $this->subject->executeUpdate();

        self::assertNull($this->states->find('pages', 4), 'deleted');
        self::assertNull($this->states->find('pages', 5), 'workspace version, the live record 1 carries the state');
    }

    #[Test]
    public function executeCopiesContentElementsFilesAndFolders(): void
    {
        $this->subject->executeUpdate();

        self::assertSame(1, $this->states->find('tt_content', 1)?->status, 'hidden records keep their status');
        self::assertSame(3, $this->states->find('sys_file_metadata', 1)?->status);
        self::assertSame(2, $this->states->find(Configuration::TABLE_FOLDER, 1)?->status);
        self::assertNull($this->states->find(Configuration::TABLE_FOLDER, 2), 'only comments');
        self::assertNull($this->states->find(Configuration::TABLE_FOLDER, 3), 'deleted');
    }

    #[Test]
    public function executeAlsoCopiesBuiltInTablesWhoseFeatureIsSwitchedOff(): void
    {
        $this->enableExtensionFeature('enableContentElementSupport', '0');
        $this->enableExtensionFeature('enableFilelistSupport', '0');

        $this->subject->executeUpdate();

        self::assertNotNull($this->states->find('tt_content', 1));
        self::assertNotNull($this->states->find('sys_file_metadata', 1));
        self::assertNotNull($this->states->find(Configuration::TABLE_FOLDER, 1));
    }

    #[Test]
    public function executeDoesNotTouchExistingRows(): void
    {
        $this->states->save(new RecordState('pages', 1, 9, null, 7, 8));

        $this->subject->executeUpdate();

        $state = $this->states->find('pages', 1);
        self::assertSame(9, $state?->status);
        self::assertNull($state->assignee);
        self::assertSame(8, $state->changedBy);
    }

    #[Test]
    public function aSecondRunCreatesNothingAndNoUpdateIsNecessaryAfterwards(): void
    {
        $this->subject->executeUpdate();
        $count = $this->countRows();

        $this->subject->executeUpdate();

        self::assertSame($count, $this->countRows());
        self::assertFalse($this->subject->updateNecessary());
        self::assertSame(5, $count);
    }

    private function countRows(): int
    {
        return $this->getConnectionPool()->getConnectionForTable(Configuration::TABLE_RECORD_STATE)
            ->count('*', Configuration::TABLE_RECORD_STATE, []);
    }
}

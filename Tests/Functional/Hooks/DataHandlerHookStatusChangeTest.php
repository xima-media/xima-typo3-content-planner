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
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\RecordStateRepository;
use Xima\XimaTypo3ContentPlanner\Service\RecordStateService;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * Status and assignee live in the record state table only: the DataHandler neither knows them as
 * fields nor keeps a state row for a record that is gone.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class DataHandlerHookStatusChangeTest extends AbstractFunctionalTestCase
{
    private const EDITABLE_PAGE = 10;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__.'/../Manager/Fixtures/status.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/statuschange_be_users.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/statuschange_pages.csv');
    }

    #[Test]
    public function aStatusInTheDatamapIsNotWrittenAnywhere(): void
    {
        $this->loginBackendUser();

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['pages' => [self::EDITABLE_PAGE => [Configuration::FIELD_STATUS => 2, Configuration::FIELD_ASSIGNEE => 1]]], []);
        $dataHandler->process_datamap();

        self::assertSame(1, $this->get(RecordStateRepository::class)->find('pages', self::EDITABLE_PAGE)?->status);
        self::assertNull($this->get(RecordStateRepository::class)->find('pages', self::EDITABLE_PAGE)->assignee);
    }

    #[Test]
    public function aNewRecordWithAStatusInTheDatamapGetsNoStateRow(): void
    {
        $this->loginBackendUser();

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['pages' => ['NEW1' => ['pid' => 0, 'title' => 'New', Configuration::FIELD_STATUS => 2]]], []);
        $dataHandler->process_datamap();

        $uid = $dataHandler->substNEWwithIDs['NEW1'] ?? null;
        self::assertIsInt($uid);
        self::assertNull($this->get(RecordStateRepository::class)->find('pages', $uid));
    }

    #[Test]
    public function deletingARecordRemovesItsStateRow(): void
    {
        $this->loginBackendUser();
        $this->get(RecordStateService::class)->write('pages', self::EDITABLE_PAGE, 2);
        self::assertSame(2, $this->get(RecordStateRepository::class)->find('pages', self::EDITABLE_PAGE)?->status);

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], ['pages' => [self::EDITABLE_PAGE => ['delete' => 1]]]);
        $dataHandler->process_cmdmap();

        self::assertSame([], $dataHandler->errorLog);
        self::assertNull($this->get(RecordStateRepository::class)->find('pages', self::EDITABLE_PAGE));
    }
}

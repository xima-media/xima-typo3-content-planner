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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Configuration;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * @author Konrad Michalik <hej@konradmichalik.dev>
 */
final class ContentElementTcaTest extends AbstractFunctionalTestCase
{
    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => [
            Configuration::EXT_KEY => ['enableContentElementSupport' => '1'],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->importSharedDataSet('status.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/tt_content.csv');
        $this->loginBackendUser();
    }

    #[Test]
    public function aContentElementHasTheCommentsFieldButNoStatusOrAssigneeField(): void
    {
        self::assertArrayHasKey(Configuration::FIELD_COMMENTS, $GLOBALS['TCA']['tt_content']['columns']);
        self::assertArrayNotHasKey(Configuration::FIELD_STATUS, $GLOBALS['TCA']['tt_content']['columns']);
        self::assertArrayNotHasKey(Configuration::FIELD_ASSIGNEE, $GLOBALS['TCA']['tt_content']['columns']);
    }

    #[Test]
    public function dataHandlerDoesNotStoreAStatusInTheLegacyColumn(): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['tt_content' => [10 => [Configuration::FIELD_STATUS => 2]]], []);
        $dataHandler->process_datamap();

        $status = $this->getConnectionPool()->getConnectionForTable('tt_content')
            ->select([Configuration::FIELD_STATUS], 'tt_content', ['uid' => 10])
            ->fetchOne();

        self::assertNotSame(2, (int) $status);
    }
}

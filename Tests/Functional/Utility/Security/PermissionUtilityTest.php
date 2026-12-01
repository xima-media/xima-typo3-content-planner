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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Utility\Security;

use PHPUnit\Framework\Attributes\{DataProvider, Test};
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

/**
 * PermissionUtilityTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class PermissionUtilityTest extends AbstractFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        PermissionUtility::resetCache();
        $this->importSharedDataSet('be_groups_with_subgroup.csv');
    }

    protected function tearDown(): void
    {
        PermissionUtility::resetCache();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function restrictedUserProvider(): iterable
    {
        yield 'restriction inherited from a subgroup' => [3];
        yield 'restriction on the directly assigned group' => [4];
    }

    #[Test]
    #[DataProvider('restrictedUserProvider')]
    public function statusRestrictionOfGroupIsApplied(int $userUid): void
    {
        $this->setUpBackendUser($userUid);

        self::assertTrue(PermissionUtility::isStatusAllowedForUser(1));
        self::assertFalse(PermissionUtility::isStatusAllowedForUser(2));
    }

    #[Test]
    #[DataProvider('restrictedUserProvider')]
    public function tableRestrictionOfGroupIsApplied(int $userUid): void
    {
        $this->setUpBackendUser($userUid);

        self::assertTrue(PermissionUtility::isTableAllowedForUser('pages'));
        self::assertFalse(PermissionUtility::isTableAllowedForUser('tt_content'));
    }
}

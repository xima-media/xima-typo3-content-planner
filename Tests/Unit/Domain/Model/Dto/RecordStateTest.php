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

namespace Xima\XimaTypo3ContentPlanner\Tests\Unit\Domain\Model\Dto;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\RecordState;

/**
 * RecordStateTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class RecordStateTest extends TestCase
{
    #[Test]
    public function fromRowCastsDatabaseStringsToTypedValues(): void
    {
        $state = RecordState::fromRow([
            'tablename' => 'pages',
            'record_uid' => '12',
            'status' => '3',
            'assignee' => '4',
            'changed_at' => '100',
            'changed_by' => '5',
            'assigned_at' => '200',
            'assigned_by' => '6',
        ]);

        self::assertSame('pages', $state->table);
        self::assertSame(12, $state->uid);
        self::assertSame(3, $state->status);
        self::assertSame(4, $state->assignee);
        self::assertSame(100, $state->changedAt);
        self::assertSame(5, $state->changedBy);
        self::assertSame(200, $state->assignedAt);
        self::assertSame(6, $state->assignedBy);
    }

    #[Test]
    public function fromRowKeepsNullStatusAndAssignee(): void
    {
        $state = RecordState::fromRow([
            'tablename' => 'tt_content',
            'record_uid' => 1,
            'status' => null,
            'assignee' => null,
            'changed_at' => 0,
            'changed_by' => 0,
            'assigned_at' => 0,
            'assigned_by' => 0,
        ]);

        self::assertNull($state->status);
        self::assertNull($state->assignee);
    }

    #[Test]
    public function isEmptyIsTrueOnlyWithoutStatusAndAssignee(): void
    {
        self::assertTrue((new RecordState('pages', 1))->isEmpty());
        self::assertFalse((new RecordState('pages', 1, status: 2))->isEmpty());
        self::assertFalse((new RecordState('pages', 1, assignee: 2))->isEmpty());
    }

    #[Test]
    public function zeroStatusAndAssigneeCountAsNone(): void
    {
        $state = new RecordState('pages', 1, 0, 0);

        self::assertNull($state->status);
        self::assertNull($state->assignee);
        self::assertTrue($state->isEmpty());
    }

    #[Test]
    public function withoutStatusClearsOnlyTheStatus(): void
    {
        $state = (new RecordState('pages', 1, 2, 3, 100, 4, 200, 5))->withoutStatus(300);

        self::assertNull($state->status);
        self::assertSame(3, $state->assignee);
        self::assertSame(300, $state->changedAt);
        self::assertSame(0, $state->changedBy);
        self::assertSame(200, $state->assignedAt);
        self::assertSame(5, $state->assignedBy);
    }
}

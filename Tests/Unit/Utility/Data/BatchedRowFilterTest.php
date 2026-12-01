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

namespace Xima\XimaTypo3ContentPlanner\Tests\Unit\Utility\Data;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Xima\XimaTypo3ContentPlanner\Utility\Data\BatchedRowFilter;

use function array_slice;

/**
 * BatchedRowFilterTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class BatchedRowFilterTest extends TestCase
{
    /** @var list<array{int, int}> */
    private array $fetchCalls = [];

    #[Test]
    public function findsAcceptedRowBehindFirstBatch(): void
    {
        $result = BatchedRowFilter::collect($this->source(range(1, 50)), static fn (int $row): bool => 30 === $row, 20, 10, 10);

        self::assertSame([30], $result);
    }

    #[Test]
    public function stopsFetchingOnceLimitIsReached(): void
    {
        $result = BatchedRowFilter::collect($this->source(range(1, 50)), static fn (int $row): bool => true, 20, 10, 10);

        self::assertSame(range(1, 20), $result);
        self::assertSame([[0, 10], [10, 10]], $this->fetchCalls);
    }

    #[Test]
    public function acceptsNoMoreRowsThanTheLimitNeeds(): void
    {
        $checked = 0;
        $accept = static function (int $row) use (&$checked): bool {
            ++$checked;

            return true;
        };

        $result = BatchedRowFilter::collect($this->source(range(1, 100)), $accept, 15, 100, 10);

        self::assertSame(range(1, 15), $result);
        self::assertSame(15, $checked);
    }

    #[Test]
    public function stopsFetchingWhenSourceIsExhausted(): void
    {
        $result = BatchedRowFilter::collect($this->source(range(1, 15)), static fn (int $row): bool => 0 === $row % 2, 20, 10, 10);

        self::assertSame([2, 4, 6, 8, 10, 12, 14], $result);
        self::assertSame([[0, 10], [10, 10]], $this->fetchCalls);
    }

    #[Test]
    public function returnsNothingForZeroLimit(): void
    {
        self::assertSame([], BatchedRowFilter::collect($this->source(range(1, 5)), static fn (int $row): bool => true, 0, 10, 10));
    }

    #[Test]
    public function stopsAfterMaxBatches(): void
    {
        $result = BatchedRowFilter::collect($this->source(range(1, 1000)), static fn (int $row): bool => $row > 30, 20, 10, 3);

        self::assertSame([], $result);
        self::assertCount(3, $this->fetchCalls);
    }

    /**
     * @param list<int> $rows
     *
     * @return callable(int, int): list<int>
     */
    private function source(array $rows): callable
    {
        return function (int $offset, int $limit) use ($rows): array {
            $this->fetchCalls[] = [$offset, $limit];

            return array_slice($rows, $offset, $limit);
        };
    }
}

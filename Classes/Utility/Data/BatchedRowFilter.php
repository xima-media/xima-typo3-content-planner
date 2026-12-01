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

namespace Xima\XimaTypo3ContentPlanner\Utility\Data;

use function array_slice;
use function count;

/**
 * BatchedRowFilter.
 *
 * Collects up to $limit accepted rows from a source that can only be filtered in PHP,
 * so a SQL LIMIT on the source alone would return too few rows.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class BatchedRowFilter
{
    /**
     * @template T
     *
     * @param callable(int, int): list<T> $fetch  receives offset and batch size, returns rows in a stable order
     * @param callable(T): bool           $accept
     *
     * @return list<T>
     */
    public static function collect(callable $fetch, callable $accept, int $limit, int $batchSize, int $maxBatches): array
    {
        $accepted = [];

        for ($batch = 0; $batch < $maxBatches && count($accepted) < $limit; ++$batch) {
            $rows = $fetch($batch * $batchSize, $batchSize);
            $accepted = [...$accepted, ...array_values(array_filter($rows, $accept))];

            if (count($rows) < $batchSize) {
                break;
            }
        }

        return array_slice($accepted, 0, max(0, $limit));
    }
}

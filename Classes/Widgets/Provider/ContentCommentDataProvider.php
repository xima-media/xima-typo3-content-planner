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

namespace Xima\XimaTypo3ContentPlanner\Widgets\Provider;

use Exception;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Dashboard\Widgets\ListDataProviderInterface;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\CommentItem;
use Xima\XimaTypo3ContentPlanner\Utility\Data\BatchedRowFilter;

use function array_map;

/**
 * ContentCommentDataProvider.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
readonly class ContentCommentDataProvider implements ListDataProviderInterface
{
    private const MAX_ITEMS = 10;

    private const FETCH_BATCH_SIZE = 100;

    // Bounds the rows inspected per request when most records are not visible to the user.
    private const FETCH_MAX_BATCHES = 10;

    public function __construct(private ConnectionPool $connectionPool) {}

    /**
     * @return CommentItem[]
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function getItems(): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(Configuration::TABLE_COMMENT);

        $query = $queryBuilder
            ->select(
                'c.uid',
                'c.content',
                'c.author',
                'c.crdate',
                'c.foreign_uid',
                'c.foreign_table',
                'c.parent_uid',
            )
            ->from(Configuration::TABLE_COMMENT, 'c')
            ->where(
                $queryBuilder->expr()->eq('c.deleted', 0),
                $queryBuilder->expr()->eq('c.resolved_date', 0),
            )
            // uid breaks crdate ties, otherwise offset batches could skip or repeat rows.
            ->orderBy('c.crdate', 'DESC')
            ->addOrderBy('c.uid', 'DESC');

        // Record permissions can only be checked in PHP, so fetch in batches until enough
        // visible comments are found instead of cutting a single LIMIT window.
        return BatchedRowFilter::collect(
            static function (int $offset, int $limit) use ($query): array {
                $rows = $query->setFirstResult($offset)->setMaxResults($limit)->executeQuery()->fetchAllAssociative();

                return array_map(self::createItem(...), $rows);
            },
            static fn (?CommentItem $item): bool => null !== $item && (bool) $item->getRelatedRecord(),
            self::MAX_ITEMS,
            self::FETCH_BATCH_SIZE,
            self::FETCH_MAX_BATCHES,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function createItem(array $row): ?CommentItem
    {
        try {
            return CommentItem::create($row);
        } catch (Exception) {
            return null;
        }
    }
}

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

use Doctrine\DBAL\{ArrayParameterType, Exception};
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Database\{Connection, ConnectionPool};
use TYPO3\CMS\Dashboard\Widgets\ListDataProviderInterface;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\HistoryItem;
use Xima\XimaTypo3ContentPlanner\Utility\Data\BatchedRowFilter;

use function array_filter;
use function array_map;
use function array_merge;
use function array_values;

/**
 * ContentUpdateDataProvider.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class ContentUpdateDataProvider implements ListDataProviderInterface
{
    private const FETCH_BATCH_SIZE = 100;

    // Bounds the rows inspected per request when most records are not visible to the user.
    private const FETCH_MAX_BATCHES = 10;

    // Without a lower bound the LIKE on history_data reads the JSON of every history row of the
    // tracked tables. The (tablename, tstamp) index turns the window into a range scan.
    private const WINDOW_DAYS = 30;

    public function __construct(private readonly ConnectionPool $connectionPool, private readonly Context $context) {}

    /**
     * @return HistoryItem[]
     *
     * @throws Exception
     */
    public function getItems(): array
    {
        $now = (int) $this->context->getPropertyFromAspect('date', 'timestamp');

        return $this->fetchUpdateData(null, $now - self::WINDOW_DAYS * 86400, 15);
    }

    /**
     * @return HistoryItem[]
     *
     * @throws Exception
     */
    public function fetchUpdateData(?int $beUser = null, ?int $tstamp = null, ?int $maxItems = null): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_history');

        $recordTables = array_merge(
            ['pages'],
            (array) ($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['registerAdditionalRecordTables'] ?? []),
        );
        $trackedTables = array_merge($recordTables, [Configuration::TABLE_COMMENT]);

        $query = $queryBuilder
            ->select(
                'h.uid',
                'h.tstamp as tstamp',
                'h.recuid as recuid',
                'h.userid as userid',
                'h.actiontype as actiontype',
                'h.tablename as tablename',
                'h.history_data as history_data',
                'b.username as username',
                'b.realName as realName',
            )
            ->from('sys_history', 'h')
            ->leftJoin('h', 'be_users', 'b', 'h.userid = b.uid')
            ->where(
                // Leading, index-friendly restriction on the indexed tablename column.
                $queryBuilder->expr()->in(
                    'h.tablename',
                    $queryBuilder->createNamedParameter($trackedTables, ArrayParameterType::STRING),
                ),
                // Comment history always qualifies; record history only when a content planner field changed.
                $queryBuilder->expr()->or(
                    $queryBuilder->expr()->eq(
                        'h.tablename',
                        $queryBuilder->createNamedParameter(Configuration::TABLE_COMMENT),
                    ),
                    $queryBuilder->expr()->like(
                        'h.history_data',
                        $queryBuilder->createNamedParameter('%tx_ximatypo3contentplanner%'),
                    ),
                ),
            )
            // uid breaks tstamp ties, otherwise offset batches could skip or repeat rows.
            ->orderBy('h.tstamp', 'DESC')
            ->addOrderBy('h.uid', 'DESC');

        if ((bool) $tstamp) {
            $query->andWhere(
                $queryBuilder->expr()->gt('h.tstamp', $queryBuilder->createNamedParameter($tstamp, Connection::PARAM_INT)),
            );
        }

        if (!(bool) $maxItems) {
            return array_values(array_filter(
                array_map(self::createItem(...), $query->executeQuery()->fetchAllAssociative()),
                self::isVisible(...),
            ));
        }

        // Record permissions can only be checked in PHP, so fetch in batches until enough
        // visible rows are found instead of cutting a single LIMIT window.
        return BatchedRowFilter::collect(
            static function (int $offset, int $limit) use ($query): array {
                $rows = $query->setFirstResult($offset)->setMaxResults($limit)->executeQuery()->fetchAllAssociative();

                return array_map(self::createItem(...), $rows);
            },
            self::isVisible(...),
            $maxItems,
            max($maxItems, self::FETCH_BATCH_SIZE),
            self::FETCH_MAX_BATCHES,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function createItem(array $row): ?HistoryItem
    {
        try {
            return HistoryItem::create($row);
        } catch (\Exception) {
            return null;
        }
    }

    private static function isVisible(?HistoryItem $item): bool
    {
        return null !== $item && '' !== $item->getHistoryData() && (bool) $item->getRelatedRecord();
    }
}

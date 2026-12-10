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

use Xima\XimaTypo3ContentPlanner\Configuration;

use function is_array;

/**
 * StatusRegistry.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class StatusRegistry
{
    /**
     * @param array<string, mixed> $config
     */
    public function getStatusIcons(array &$config): void
    {
        foreach (Configuration\Icons::STATUS_ICONS as $icon) {
            $config['items'][] = [
                $icon,
                $icon,
                "$icon-black",
            ];
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public function getStatusColors(array &$config): void
    {
        foreach (Configuration\Colors::STATUS_COLORS as $color) {
            $config['items'][] = [
                $color,
                $color,
                "color-$color",
            ];
        }
    }

    /**
     * Get all record tables registered for Content Planner status management.
     *
     * @param array<string, mixed> $config
     */
    public function getRecordTablesForTCA(array &$config): void
    {
        $tables = self::getRegisteredTables();

        foreach ($tables as $table) {
            $label = $GLOBALS['TCA'][$table]['ctrl']['title'] ?? $table;
            $config['items'][] = [
                'label' => $label,
                'value' => $table,
            ];
        }
    }

    /**
     * Get all tables registered for Content Planner status management.
     *
     * @return array<int, string>
     */
    public static function getRegisteredTables(): array
    {
        // Core tables that always have Content Planner fields
        $tables = ['pages', 'tt_content', 'sys_file_metadata'];

        // Add additional tables registered via extension configuration
        $additionalTables = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['registerAdditionalRecordTables'] ?? [];

        if (is_array($additionalTables)) {
            $tables = array_merge($tables, $additionalTables);
        }

        return array_unique($tables);
    }
}

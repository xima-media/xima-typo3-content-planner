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

namespace Xima\XimaTypo3ContentPlanner\Utility\Security;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;

/**
 * Decides whether a user may store a new comment with the given fields.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class CommentCreationGuard
{
    /**
     * Admins, which includes the CLI user, skip the permission and access checks. The target of the
     * comment must be a real record for everyone, so nobody stores a comment that no record shows.
     *
     * @param array<string, mixed> $fields
     */
    public static function isAllowed(array $fields, BackendUserAuthentication $backendUser): bool
    {
        $foreignTable = (string) ($fields['foreign_table'] ?? '');
        $foreignUid = (int) ($fields['foreign_uid'] ?? 0);
        // The inline comments form submits no target, the inline relation sets it once the record
        // is saved. The record is then authorized by the core, which checks the edit access of it.
        $hasTarget = '' !== $foreignTable || 0 !== $foreignUid;

        $record = $hasTarget ? self::findRecord($foreignTable, $foreignUid) : null;
        if ($hasTarget && null === $record) {
            return false;
        }

        if ($backendUser->isAdmin()) {
            return true;
        }

        // The permission helpers read the global backend user, but the DataHandler acts for the
        // user handed to start(), which is not necessarily the global one.
        $previousUser = $GLOBALS['BE_USER'] ?? null;
        $GLOBALS['BE_USER'] = $backendUser;
        try {
            return PermissionUtility::canCreateComment()
                && (null === $record || self::isNotBoundToAPage($foreignTable, $record) || PermissionUtility::checkAccessForRecord($foreignTable, $record));
        } finally {
            $GLOBALS['BE_USER'] = $previousUser;
        }
    }

    /**
     * Folder status rows and file metadata sit on pid 0, which no page permission covers, so the page
     * based access check would reject them for every non-admin. The UI offers comments there on the
     * create permission alone.
     *
     * @param array<string, mixed> $record
     */
    private static function isNotBoundToAPage(string $table, array $record): bool
    {
        return 'pages' !== $table && 0 === (int) ($record['pid'] ?? 0);
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function findRecord(string $table, int $uid): ?array
    {
        if (!ExtensionUtility::isRegisteredRecordTable($table)) {
            return null;
        }

        return BackendUtility::getRecord($table, $uid);
    }
}

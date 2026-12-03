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
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;

use function in_array;

/**
 * Decides whether a user may store a new comment with the given fields.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class CommentCreationGuard
{
    private const RECORDS_WITHOUT_A_PAGE = ['sys_file_metadata', Configuration::TABLE_FOLDER];

    /**
     * Admins, which includes the CLI user, skip the permission and access checks. A comment that names
     * a target needs a real record for everyone. A comment without any target is the inline comment
     * form: the inline relation sets the target from the record being saved, which the core authorizes.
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
                && (null === $record || self::canSee($foreignTable, $record, $backendUser));
        } finally {
            $GLOBALS['BE_USER'] = $previousUser;
        }
    }

    /**
     * @param array<string, mixed> $record
     */
    private static function canSee(string $table, array $record, BackendUserAuthentication $backendUser): bool
    {
        // checkAccessForRecord() also demands that the parent page is readable, which a user with a
        // mount on a subtree does not have for the root of the mount.
        if ('pages' === $table) {
            return $backendUser->check('tables_select', 'pages') && $backendUser->doesUserHaveAccess($record, Permission::PAGE_SHOW);
        }

        // Folder status rows and file metadata sit on pid 0, which no page permission covers, so the
        // page based check would reject them for every non-admin. The UI offers comments there on the
        // create permission alone.
        return in_array($table, self::RECORDS_WITHOUT_A_PAGE, true) || PermissionUtility::checkAccessForRecord($table, $record);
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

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

namespace Xima\XimaTypo3ContentPlanner\Service;

use Doctrine\DBAL\Exception;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{BackendUserRepository, RecordRepository};
use Xima\XimaTypo3ContentPlanner\Manager\StatusChangeManager;

use function array_column;
use function array_intersect_key;
use function array_key_exists;
use function array_map;
use function in_array;
use function is_array;
use function is_int;
use function is_numeric;

/**
 * RecordStateChanger.
 *
 * The evented way to change status and assignee, for the backend UI: permissions, reset and
 * auto-assignment rules and the events are the ones of the DataHandler path
 * ({@see StatusChangeManager}), the state is written through {@see RecordStateService}.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final readonly class RecordStateChanger
{
    private const FIELDS = [Configuration::FIELD_STATUS, Configuration::FIELD_ASSIGNEE];

    public function __construct(
        private RecordRepository $recordRepository,
        private BackendUserRepository $backendUserRepository,
        private RecordStateService $recordStateService,
        private StatusChangeManager $statusChangeManager,
    ) {}

    /**
     * $status and $assignee: false leaves the value alone, null clears it. A version in a
     * workspace is resolved to its live record. Returns false when the record does not exist, the
     * current user may not edit it, the status or assignee is not allowed or the assignee cannot be
     * assigned.
     *
     * @throws Exception
     */
    public function change(string $table, int $uid, int|false|null $status = false, int|false|null $assignee = false): bool
    {
        if ($status < 0 || $assignee < 0) {
            return false;
        }

        $liveUid = $this->liveUid($table, $uid);
        $current = $this->recordRepository->findByUid($table, $liveUid, true);
        if (!is_array($current) || !$this->mayEdit($table, $liveUid) || !$this->isAssignable($assignee, $current)) {
            return false;
        }

        $requested = [];
        if (false !== $status) {
            // 0, not null: the shaping treats a status that is not set as "not part of the request"
            $requested[Configuration::FIELD_STATUS] = $status ?? 0;
        }
        if (false !== $assignee) {
            $requested[Configuration::FIELD_ASSIGNEE] = $assignee;
        }

        $shaped = $this->statusChangeManager->processContentPlannerFields($requested, $table, $liveUid);
        if ([] === array_intersect_key($shaped, $requested)) {
            return false;
        }

        $this->recordStateService->write(
            $table,
            $liveUid,
            $this->normalized(array_key_exists(Configuration::FIELD_STATUS, $shaped) ? $shaped[Configuration::FIELD_STATUS] : ($current[Configuration::FIELD_STATUS] ?? null)),
            array_key_exists(Configuration::FIELD_ASSIGNEE, $shaped) ? $this->normalized($shaped[Configuration::FIELD_ASSIGNEE]) : false,
        );
        $this->statusChangeManager->applyStatusChangeSideEffects($table, $liveUid, $this->changedFields($shaped, $current));

        return true;
    }

    private function liveUid(string $table, int $uid): int
    {
        // Read from the TCA, the workspaces extension may not be loaded (see getLiveVersionIdOfRecord())
        if (true !== ($GLOBALS['TCA'][$table]['ctrl']['versioningWS'] ?? false)) {
            return $uid;
        }

        $liveUid = (int) (BackendUtility::getRecord($table, $uid, 't3ver_oid')['t3ver_oid'] ?? 0);

        return $liveUid > 0 ? $liveUid : $uid;
    }

    /**
     * Only what really differs from the record, like the field array the core stores.
     *
     * @param array<string, mixed> $shaped
     * @param array<string, mixed> $current
     *
     * @return array<string, mixed>
     */
    private function changedFields(array $shaped, array $current): array
    {
        $changed = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $shaped) && $this->normalized($shaped[$field]) !== $this->normalized($current[$field] ?? null)) {
                $changed[$field] = $shaped[$field];
            }
        }

        return $changed;
    }

    /**
     * What the DataHandler enforced for a record update: the table in the user's modify list, the
     * edit permission on the page, and the record internals (language, editlock, authMode). The
     * record is loaded completely, the internals check needs columns the planner query does not select.
     */
    private function mayEdit(string $table, int $uid): bool
    {
        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];
        $record = BackendUtility::getRecord($table, $uid);
        if (!is_array($record) || !isset($GLOBALS['TCA'][$table])) {
            return false;
        }

        if ($backendUser->isAdmin()) {
            return true;
        }

        return $backendUser->check('tables_modify', $table)
            && $this->hasPageEditPermission($backendUser, $table, $record)
            && $this->passesRecordInternals($backendUser, $table, $record)
            && (0 === $backendUser->workspace || $backendUser->workspaceCheckStageForCurrent(0));
    }

    /**
     * @param array<string, mixed> $record
     */
    private function hasPageEditPermission(BackendUserAuthentication $backendUser, string $table, array $record): bool
    {
        if ('pages' === $table) {
            return $backendUser->doesUserHaveAccess($record, Permission::PAGE_EDIT);
        }
        // Records outside the page tree (file metadata) have no page to check
        if ((int) ($record['pid'] ?? 0) <= 0) {
            return true;
        }

        $page = BackendUtility::getRecord('pages', (int) $record['pid']);

        return is_array($page) && $backendUser->doesUserHaveAccess($page, Permission::CONTENT_EDIT);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function passesRecordInternals(BackendUserAuthentication $backendUser, string $table, array $record): bool
    {
        // Deprecated in v14 in favour of checkRecordEditAccess(), which v13 does not have. Removed in v15.
        return $backendUser->recordEditAccessInternals($table, $record);
    }

    /**
     * The assignee is a user who may be assigned at all, or the one already assigned.
     *
     * @param array<string, mixed> $current
     */
    private function isAssignable(int|false|null $assignee, array $current): bool
    {
        if (!is_int($assignee) || 0 === $assignee || $assignee === $this->normalized($current[Configuration::FIELD_ASSIGNEE] ?? null)) {
            return true;
        }

        return in_array($assignee, array_map(intval(...), array_column($this->backendUserRepository->findAllWithPermission(), 'uid')), true);
    }

    private function normalized(mixed $value): ?int
    {
        return is_numeric($value) && $value > 0 ? (int) $value : null;
    }
}

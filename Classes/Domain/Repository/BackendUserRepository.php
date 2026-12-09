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

namespace Xima\XimaTypo3ContentPlanner\Domain\Repository;

use Doctrine\DBAL\Exception;
use TYPO3\CMS\Core\Database\{Connection, ConnectionPool};
use TYPO3\CMS\Core\Localization\LanguageService;
use Xima\XimaTypo3ContentPlanner\Configuration;

use function array_key_exists;
use function count;
use function in_array;
use function intval;
use function is_array;

/**
 * BackendUserRepository.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class BackendUserRepository
{
    private const AVATAR_COLUMNS = ['uid', 'username', 'realName', 'admin', 'disable', 'starttime', 'endtime', 'deleted'];

    /**
     * Request-level memoization of resolved display names, keyed by user uid.
     * The same author/assignee is typically rendered many times per request
     * (e.g. once per comment or list row).
     *
     * @var array<int, string>
     */
    private array $usernameCache = [];

    /**
     * @var array<int, string>
     */
    private array $displayNameCache = [];

    public function __construct(private readonly ConnectionPool $connectionPool) {}

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws Exception
     */
    public function findAll(): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('be_users');

        return $queryBuilder
            ->select('uid', 'username', 'realName')
            ->from('be_users')
            ->where($queryBuilder->expr()->eq('deleted', 0))
            ->executeQuery()->fetchAllAssociative();
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws Exception
     */
    public function findAllWithPermission(): array
    {
        // First, get all group UIDs that have the permission (including subgroups recursively)
        $authorizedGroupUids = $this->getGroupUidsWithAnyPermission([
            Configuration::PERMISSION_GROUP.':'.Configuration::PERMISSION_CONTENT_STATUS,
            Configuration::PERMISSION_GROUP.':'.Configuration::PERMISSION_VIEW_ONLY,
            Configuration::PERMISSION_GROUP.':'.Configuration::PERMISSION_FULL_ACCESS,
        ]);

        // Build query for users
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('be_users');
        $query = $queryBuilder
            ->select('be_users.uid', 'be_users.username', 'be_users.realName')
            ->from('be_users')
            ->where(
                $queryBuilder->expr()->eq('be_users.deleted', 0),
                $queryBuilder->expr()->eq('be_users.disable', 0),
                // The CLI system user is an admin, but nobody can be assigned, mentioned or named as a watcher through it.
                $queryBuilder->expr()->neq('be_users.username', $queryBuilder->createNamedParameter('_cli_', Connection::PARAM_STR)),
            )
            ->orderBy('be_users.username');

        // Add condition: admin users OR users that belong to authorized groups
        if ([] !== $authorizedGroupUids) {
            $orConditions = [
                $queryBuilder->expr()->eq('be_users.admin', 1),
            ];

            // Check if user's usergroup field contains any of the authorized group UIDs
            foreach ($authorizedGroupUids as $groupUid) {
                $orConditions[] = $queryBuilder->expr()->inSet('be_users.usergroup', (string) $groupUid);
            }

            $query->andWhere($queryBuilder->expr()->or(...$orConditions));
        } else {
            // Only admin users if no groups have the permission
            $query->andWhere($queryBuilder->expr()->eq('be_users.admin', 1));
        }

        return $query->executeQuery()->fetchAllAssociative();
    }

    /**
     * Columns the backend avatar and its record icon read, no password hash, MFA or uc data.
     *
     * @return array<string, mixed>|bool
     *
     * @throws Exception
     */
    public function findByUid(int $uid): array|bool
    {
        return $this->findColumnsByUid($uid, self::AVATAR_COLUMNS);
    }

    /**
     * The avatar columns plus the contact data: address, language and the notification opt-in flags.
     *
     * @return array<string, mixed>|bool
     *
     * @throws Exception
     */
    public function findContactByUid(int $uid): array|bool
    {
        return $this->findColumnsByUid($uid, [
            ...self::AVATAR_COLUMNS,
            'email',
            'lang',
            Configuration::FIELD_USER_DIGEST,
            Configuration::FIELD_USER_IMMEDIATE_EMAIL,
        ]);
    }

    /**
     * Narrows a list of backend user UIDs to those that can still log in, i.e. neither
     * deleted nor disabled. A single query regardless of how many UIDs are passed.
     *
     * Two callers rely on it: the notification dispatcher, to avoid addressing accounts that
     * no longer exist, and
     * {@see \Xima\XimaTypo3ContentPlanner\Service\Notification\Retention\NotificationRetentionService},
     * to detect orphaned watcher/notification rows. A hard-deleted uid is simply absent from
     * the result, the same as a soft-deleted one: both mean the row has no reachable
     * recipient any more.
     *
     * @param list<int> $uids
     *
     * @return list<int>
     *
     * @throws Exception
     */
    public function filterActiveUids(array $uids): array
    {
        if ([] === $uids) {
            return [];
        }

        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('be_users');

        $rows = $queryBuilder
            ->select('uid')
            ->from('be_users')
            ->where(
                $queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($uids, Connection::PARAM_INT_ARRAY)),
                $queryBuilder->expr()->eq('deleted', 0),
                $queryBuilder->expr()->eq('disable', 0),
            )
            ->executeQuery()
            ->fetchFirstColumn();

        return array_map(intval(...), $rows);
    }

    /**
     * @return array<string, mixed>|bool
     *
     * @throws Exception
     */
    public function findByUsername(string $username): array|bool
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('be_users');

        return $queryBuilder
            ->select('*')
            ->from('be_users')
            ->where(
                $queryBuilder->expr()->eq('username', $queryBuilder->createNamedParameter($username, Connection::PARAM_STR)),
            )
            ->executeQuery()->fetchAssociative();
    }

    /**
     * @ToDo: Check if there is a core function to get the username by uid
     *
     * @throws Exception
     */
    public function getUsernameByUid(?int $uid): string
    {
        if (!(bool) $uid) {
            return '';
        }

        if (array_key_exists($uid, $this->usernameCache)) {
            return $this->usernameCache[$uid];
        }

        $user = $this->formatDisplayName($this->fetchUsernameAndRealName($uid));
        if ('' !== $user) {
            $user = htmlspecialchars($user, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        }

        return $this->usernameCache[$uid] = $user;
    }

    /**
     * The name as people say it: the real name, the username when there is none, and "System" for
     * the CLI user. Raw like {@see self::getDisplayNameByUid()}, for a template to escape.
     *
     * @throws Exception
     */
    public function getShortNameByUid(int $uid): string
    {
        if ($uid <= 0) {
            return '';
        }

        $user = $this->fetchUsernameAndRealName($uid);
        if (!is_array($user)) {
            return '';
        }

        if ('_cli_' === $user['username']) {
            return $this->getSystemLabel();
        }

        return (string) ($user['realName'] ?: $user['username']);
    }

    /**
     * Raw (non-HTML-escaped) counterpart to {@see self::getUsernameByUid()}, for consumers that
     * render into a non-HTML context (e.g. the plain-text part of the email digest, issue #302)
     * and would otherwise double-escape or leak HTML entities into their output.
     *
     * @throws Exception
     */
    public function getDisplayNameByUid(?int $uid): string
    {
        if (!(bool) $uid) {
            return '';
        }

        if (array_key_exists($uid, $this->displayNameCache)) {
            return $this->displayNameCache[$uid];
        }

        return $this->displayNameCache[$uid] = $this->formatDisplayName($this->fetchUsernameAndRealName($uid));
    }

    /**
     * The scheduler and CLI commands act as `_cli_`, which means nothing to an editor.
     */
    public function getSystemLabel(): string
    {
        $languageService = $GLOBALS['LANG'] ?? null;
        $label = $languageService instanceof LanguageService
            ? $languageService->sL('LLL:EXT:'.Configuration::EXT_KEY.'/Resources/Private/Language/locallang_be.xlf:notification.actor.system')
            : '';

        return '' !== $label ? $label : 'System';
    }

    /**
     * @param list<string> $columns
     *
     * @return array<string, mixed>|bool
     *
     * @throws Exception
     */
    private function findColumnsByUid(int $uid, array $columns): array|bool
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('be_users');

        return $queryBuilder
            ->select(...$columns)
            ->from('be_users')
            ->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)),
            )
            ->executeQuery()->fetchAssociative();
    }

    /**
     * @return array<string, mixed>|false
     *
     * @throws Exception
     */
    private function fetchUsernameAndRealName(int $uid): array|false
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('be_users');

        return $queryBuilder
            ->select('username', 'realName')
            ->from('be_users')
            ->where(
                $queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, Connection::PARAM_INT)),
            )
            ->executeQuery()->fetchAssociative();
    }

    /**
     * @param array<string, mixed>|false $userRecord
     */
    private function formatDisplayName(array|false $userRecord): string
    {
        if (!is_array($userRecord)) {
            return '';
        }

        if ('_cli_' === $userRecord['username']) {
            return $this->getSystemLabel();
        }

        $user = $userRecord['username'];
        if ((bool) $userRecord['realName']) {
            $user = $userRecord['realName'].' ('.$user.')';
        }

        return (string) $user;
    }

    /**
     * Get all group UIDs that have any of the given permissions (recursively including subgroups).
     *
     * @param array<string> $permissions The permissions to check
     *
     * @return array<int> Array of group UIDs
     *
     * @throws Exception
     */
    private function getGroupUidsWithAnyPermission(array $permissions): array
    {
        $allGroups = $this->fetchAllBackendGroups();
        $groupMap = $this->buildGroupMap($allGroups);
        $authorizedGroups = $this->findDirectlyAuthorizedGroupsByAny($groupMap, $permissions);
        $authorizedGroups = $this->expandAuthorizationToParentGroups($groupMap, $authorizedGroups);

        return array_keys($authorizedGroups);
    }

    /**
     * @return array<int, array<string, mixed>>
     *
     * @throws Exception
     */
    private function fetchAllBackendGroups(): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('be_groups');

        return $queryBuilder
            ->select('uid', 'subgroup', 'custom_options')
            ->from('be_groups')
            ->where($queryBuilder->expr()->eq('deleted', 0))
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * @param array<int, array<string, mixed>> $allGroups
     *
     * @return array<int, array{custom_options: string, subgroups: array<int>}>
     */
    private function buildGroupMap(array $allGroups): array
    {
        $groupMap = [];
        foreach ($allGroups as $group) {
            $groupMap[(int) $group['uid']] = [
                'custom_options' => $group['custom_options'] ?? '',
                'subgroups' => ($group['subgroup'] ?? '') !== '' ? array_map(intval(...), explode(',', (string) $group['subgroup'])) : [],
            ];
        }

        return $groupMap;
    }

    /**
     * @param array<int, array{custom_options: string, subgroups: array<int>}> $groupMap
     * @param array<string>                                                    $permissions
     *
     * @return array<int, true>
     */
    private function findDirectlyAuthorizedGroupsByAny(array $groupMap, array $permissions): array
    {
        $authorizedGroups = [];
        foreach ($groupMap as $uid => $data) {
            if ($this->hasAnyPermission($data['custom_options'], $permissions)) {
                $authorizedGroups[$uid] = true;
            }
        }

        return $authorizedGroups;
    }

    /**
     * @param array<int, array{custom_options: string, subgroups: array<int>}> $groupMap
     * @param array<int, true>                                                 $authorizedGroups
     *
     * @return array<int, true>
     */
    private function expandAuthorizationToParentGroups(array $groupMap, array $authorizedGroups): array
    {
        $changed = true;
        while ($changed) {
            $previousCount = count($authorizedGroups);
            $authorizedGroups = $this->authorizeGroupsWithAuthorizedSubgroups($groupMap, $authorizedGroups);
            $changed = count($authorizedGroups) !== $previousCount;
        }

        return $authorizedGroups;
    }

    /**
     * @param array<int, array{custom_options: string, subgroups: array<int>}> $groupMap
     * @param array<int, true>                                                 $authorizedGroups
     *
     * @return array<int, true>
     */
    private function authorizeGroupsWithAuthorizedSubgroups(array $groupMap, array $authorizedGroups): array
    {
        foreach ($groupMap as $uid => $data) {
            if (isset($authorizedGroups[$uid]) || !$this->hasAuthorizedSubgroup($data['subgroups'], $authorizedGroups)) {
                continue;
            }

            $authorizedGroups[$uid] = true;
        }

        return $authorizedGroups;
    }

    /**
     * @param array<int>       $subgroups
     * @param array<int, true> $authorizedGroups
     */
    private function hasAuthorizedSubgroup(array $subgroups, array $authorizedGroups): bool
    {
        foreach ($subgroups as $subgroupUid) {
            if (isset($authorizedGroups[$subgroupUid])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if a custom_options string contains any of the given permissions.
     *
     * @param string        $customOptions The custom_options field value
     * @param array<string> $permissions   The permissions to check
     */
    private function hasAnyPermission(string $customOptions, array $permissions): bool
    {
        if ('' === $customOptions) {
            return false;
        }

        // custom_options is stored as comma-separated values
        $options = array_map(trim(...), explode(',', $customOptions));

        foreach ($permissions as $permission) {
            if (in_array($permission, $options, true)) {
                return true;
            }
        }

        return false;
    }
}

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

namespace Xima\XimaTypo3ContentPlanner;

use TYPO3\CMS\Backend\Controller\Page\TreeController as BackendTreeController;
use TYPO3\CMS\Backend\Form\FormDataProvider\EvaluateDisplayConditions;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use Xima\XimaTypo3ContentPlanner\Backend\Toolbar\NotificationToolbarItem;
use Xima\XimaTypo3ContentPlanner\Controller\TreeController;
use Xima\XimaTypo3ContentPlanner\Form\FormDataProvider\ContentPlannerFieldsReadOnly;
use Xima\XimaTypo3ContentPlanner\Hooks\DataHandlerHook;

/**
 * Configuration.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class Configuration
{
    final public const EXT_KEY = 'xima_typo3_content_planner';
    final public const EXT_NAME = 'XimaTypo3ContentPlanner';

    final public const FEATURE_AUTO_ASSIGN = 'autoAssignment';
    final public const FEATURE_CURRENT_ASSIGNEE_HIGHLIGHT = 'currentAssigneeHighlight';
    final public const FEATURE_CLEAR_COMMENTS_ON_STATUS_RESET = 'clearCommentsOnStatusReset';
    final public const FEATURE_RECORD_LIST_STATUS_INFO = 'recordListStatusInfo';
    final public const FEATURE_RECORD_EDIT_HEADER_INFO = 'recordEditHeaderInfo';
    final public const FEATURE_WEB_LIST_HEADER_INFO = 'webListHeaderInfo';
    final public const FEATURE_TREE_STATUS_INFORMATION = 'treeStatusInformation';
    final public const FEATURE_RESET_CONTENT_ELEMENT_STATUS_ON_PAGE_RESET = 'resetContentElementStatusOnPageReset';
    final public const FEATURE_COMMENT_TODOS = 'commentTodos';
    final public const FEATURE_PAGETREE_FACETS_INTEGRATION = 'enablePagetreeFacetsIntegration';
    final public const FEATURE_NOTIFICATION_CHANNEL_DATABASE = 'notificationChannelDatabase';
    final public const FEATURE_NOTIFICATION_DIGEST_EMAIL = 'notificationDigestEmail';
    final public const FEATURE_NOTIFICATION_IMMEDIATE_EMAIL = 'notificationImmediateEmail';

    /*
     * Issue #309: content change notifications for watched pages/content elements. Off by
     * default, unlike every other notification feature flag above - this one fires on every
     * save/publish of a watched (or watched-page's content element) record, so an installation
     * has to opt in deliberately rather than being defaulted into it.
     */
    final public const FEATURE_NOTIFICATION_CONTENT_CHANGED = 'notificationContentChanged';
    final public const CONF_NOTIFICATION_POLL_INTERVAL = 'notificationPollInterval';
    final public const CONF_NOTIFICATION_DIGEST_BACKEND_BASE_URL = 'notificationDigestBackendBaseUrl';
    final public const CONF_NOTIFICATION_RETENTION_READ_DAYS = 'notificationRetentionReadDays';
    final public const CONF_NOTIFICATION_RETENTION_UNREAD_DAYS = 'notificationRetentionUnreadDays';

    // be_users column: per-user opt-out toggle for the email digest (issue #302), default on.
    final public const FIELD_USER_DIGEST = 'tx_ximatypo3contentplanner_digest';

    /*
     * be_users column: per-user email frequency toggle (issue #306), default off (daily digest).
     * Only relevant when FIELD_USER_DIGEST is on: switches that recipient from the daily digest
     * (#302) to the throttled per-event immediate channel - see ImmediateEmailChannel.
     */
    final public const FIELD_USER_IMMEDIATE_EMAIL = 'tx_ximatypo3contentplanner_immediate_email';

    /*
     * CP-25 (#324): banner|chip|docked toggle for how status/assignee/comment information is
     * displayed across the backend. "chip" (default from v3.0, breaking) shows a compact
     * doc header trio (status dropdown, assignee button, comment button) built from
     * ModifyButtonBarEventListener and retires the injected banner markup from
     * RecordEditModifier. "banner" keeps the pre-3.0 full-width
     * banner/overlay behaviour for installations that want the added prominence (e.g.
     * migration projects). "docked" replaces the doc header trio and the above-content
     * banner with a single narrow bar spliced into the doc header's button row by
     * DockedHeaderModifier - scoped to the page module only, other contexts (record edit,
     * file list) fall back to the "chip" rendering.
     */
    final public const FEATURE_HEADER_DISPLAY_MODE = 'headerDisplayMode';
    final public const HEADER_DISPLAY_MODE_BANNER = 'banner';
    final public const HEADER_DISPLAY_MODE_CHIP = 'chip';
    final public const HEADER_DISPLAY_MODE_DOCKED = 'docked';

    final public const CACHE_IDENTIFIER = 'ximatypo3contentplanner';

    /*
     * CP-20 (#322): internal-only, non-breaking rename of the JS module
     * specifier. Unlike EXT_KEY/CACHE_IDENTIFIER above, this one intentionally
     * drops the "xima" vendor branding per the CP-17 decision (#321).
     */
    final public const JAVASCRIPT_MODULE_PREFIX = '@content-planner/';

    /*
     * The page and file tree paint only the highest-priority label per node. The status
     * label therefore has to outrank the labels core appends before our event listeners
     * run: the TSconfig label (priority 0) and the background color label (priority -1).
     * The empty label, which only exists to stop labels from being inherited by child
     * nodes, has to stay below both so it never suppresses them.
     */
    final public const TREE_LABEL_PRIORITY_STATUS = 100;
    final public const TREE_LABEL_PRIORITY_EMPTY = -2;

    final public const TABLE_FOLDER = 'tx_ximatypo3contentplanner_folder';
    final public const TABLE_COMMENT = 'tx_ximatypo3contentplanner_comment';
    final public const TABLE_WATCHER = 'tx_ximatypo3contentplanner_watcher';
    final public const TABLE_NOTIFICATION = 'tx_ximatypo3contentplanner_notification';
    final public const TABLE_IMMEDIATE_QUEUE = 'tx_ximatypo3contentplanner_immediate_queue';
    final public const TABLE_RECORD_STATE = 'tx_ximatypo3contentplanner_record_state';

    /*
     * Up to and including v3, this held 'tx_ximatypo3contentplanner_status' — the name of
     * the status *field* below, not of the status table. Nothing compared equal to it, so
     * DataHandlerHook never cleared a deleted status off the records referencing it.
     */
    final public const TABLE_STATUS = 'tx_ximatypo3contentplanner_domain_model_status';

    final public const FIELD_STATUS = 'tx_ximatypo3contentplanner_status';
    final public const FIELD_ASSIGNEE = 'tx_ximatypo3contentplanner_assignee';
    final public const FIELD_COMMENTS = 'tx_ximatypo3contentplanner_comments';

    /*
     * CP-27 (#326): marks a status record as the "initial status" - the one applied
     * automatically by the comment-first one-click flow. DataHandlerHook enforces that at
     * most one status carries this flag (see StatusDefaultManager).
     */
    final public const FIELD_STATUS_IS_DEFAULT = 'is_default';

    // Permission identifiers
    final public const PERMISSION_GROUP = 'tx_ximatypo3contentplanner';
    final public const PERMISSION_VIEW_ONLY = 'view-only';
    final public const PERMISSION_CONTENT_STATUS = 'content-status'; // Legacy key, now labeled "Full Access"
    final public const PERMISSION_FULL_ACCESS = 'full-access'; // Deprecated, use PERMISSION_CONTENT_STATUS

    // Status Permissions
    final public const PERMISSION_STATUS_CHANGE = 'status-change';
    final public const PERMISSION_STATUS_UNSET = 'status-unset';

    // Comment Permissions
    final public const PERMISSION_COMMENT_CREATE = 'comment-create';
    final public const PERMISSION_COMMENT_EDIT_OWN = 'comment-edit-own';
    final public const PERMISSION_COMMENT_EDIT_FOREIGN = 'comment-edit-foreign';
    final public const PERMISSION_COMMENT_RESOLVE = 'comment-resolve';
    final public const PERMISSION_COMMENT_DELETE_OWN = 'comment-delete-own';
    final public const PERMISSION_COMMENT_DELETE_FOREIGN = 'comment-delete-foreign';

    // Assignment Permissions
    final public const PERMISSION_ASSIGN_SELF = 'assign-self';
    final public const PERMISSION_ASSIGN_OTHERS = 'assign-others';

    /*
     * XCLASSes core's page tree TreeController to append FIELD_STATUS and
     * FIELD_COMMENTS to the fields fetched per page tree node (see
     * Controller/TreeController::initializePageTreeRepository()). Without it,
     * AfterPageTreeItemsPreparedListener would have no status/comment data to
     * read off `$item['_page']`, and the only alternative is an additional
     * lookup query per tree node (N+1) since AfterPageTreeItemsPreparedEvent
     * fires after the tree's own SQL query already ran with a fixed field list,
     * and AfterRawPageRowPreparedEvent fires per already-fetched row, too late
     * to widen that SELECT.
     *
     * One override serves both v13 and v14: core's
     * initializePageTreeRepository() is byte-identical between them.
     *
     * Note that $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects']
     * [BackendTreeController::class] only accepts one registrant, so this is a
     * hard conflict with any other extension overriding the page tree's
     * TreeController. See the Developer Corner "Page tree integration"
     * documentation for the full rationale, the version comparison and the
     * conflict-resolution options.
     */
    public static function overrideClasses(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['Objects'][BackendTreeController::class] = [
            'className' => TreeController::class,
        ];
    }

    public static function registerHooks(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processDatamapClass'][] = DataHandlerHook::class;
        $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['processCmdmapClass'][] = DataHandlerHook::class;
    }

    public static function registerCache(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['caching']['cacheConfigurations']['ximatypo3contentplanner_cache'] ??= [];
        $GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['t3lib/class.t3lib_tcemain.php']['clearCachePostProc']['ximatypo3contentplanner_cache'] = DataHandlerHook::class.'->clearCachePostProc';
    }

    public static function addRegister(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][self::EXT_KEY]['registerAdditionalRecordTables'] = [];
    }

    public static function registerFormDataProviders(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['SYS']['formEngine']['formDataGroup']['tcaDatabaseRecord'][ContentPlannerFieldsReadOnly::class] = [
            'depends' => [
                EvaluateDisplayConditions::class,
            ],
        ];
    }

    public static function addRtePresets(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['RTE']['Presets']['comments'] = 'EXT:'.self::EXT_KEY.'/Configuration/RTE/Comments.yaml';
    }

    /**
     * Registers this extension's Fluid mail templates (issue #302's email digest) as an
     * *additional* root path, appended after any already registered - e.g. by a site package -
     * so a site can override `NotificationDigest.html`/`.txt` by adding its own path with a
     * higher-priority (numerically larger) array key, per the standard TYPO3
     * `$GLOBALS['TYPO3_CONF_VARS']['MAIL']['templateRootPaths']` override mechanism documented in
     * `TYPO3\CMS\Core\Mail\FluidEmail`.
     */
    public static function registerMailTemplates(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['MAIL']['templateRootPaths'][] = 'EXT:'.self::EXT_KEY.'/Resources/Private/Templates/Mail/';
    }

    public static function registerUserSettings(): void
    {
        $tabLabel = 'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:content_planner';
        $fields = [
            'tx_ximatypo3contentplanner_hide' => 'be_users.tx_ximatypo3contentplanner_hide',
            self::FIELD_USER_DIGEST => 'be_users.tx_ximatypo3contentplanner_digest',
            self::FIELD_USER_IMMEDIATE_EMAIL => 'be_users.tx_ximatypo3contentplanner_immediate_email',
        ];
        $showitemAddition = '--div--;'.$tabLabel.','.implode(',', array_keys($fields));

        // TYPO3 v14.2+ migrated user settings to TCA. The legacy
        // $GLOBALS['TYPO3_USER_SETTINGS'] format without a 'config' key
        // triggers a null pointer when opening the user settings module
        // on v14.3. See https://docs.typo3.org/permalink/t3coreapi:user-settings-extending-migration
        if (method_exists(ExtensionManagementUtility::class, 'addUserSetting')) {
            foreach ($fields as $field => $labelKey) {
                $GLOBALS['TCA']['be_users']['columns']['user_settings']['columns'][$field] = [
                    'label' => 'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:'.$labelKey,
                    'description' => 'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:'.$labelKey.'.description',
                    'config' => [
                        'type' => 'check',
                        'renderType' => 'checkboxToggle',
                    ],
                    'table' => 'be_users',
                ];
            }

            $GLOBALS['TCA']['be_users']['columns']['user_settings']['showitem']
                = ($GLOBALS['TCA']['be_users']['columns']['user_settings']['showitem'] ?? '').','.$showitemAddition;

            return;
        }

        foreach ($fields as $field => $labelKey) {
            $GLOBALS['TYPO3_USER_SETTINGS']['columns'][$field] = [
                'label' => 'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:'.$labelKey,
                'description' => 'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:'.$labelKey.'.description',
                'type' => 'check',
                'table' => 'be_users',
            ];
        }

        $GLOBALS['TYPO3_USER_SETTINGS']['showitem'] = ($GLOBALS['TYPO3_USER_SETTINGS']['showitem'] ?? '').','.$showitemAddition;
    }

    public static function registerPermissions(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['BE']['customPermOptions'][self::PERMISSION_GROUP] = [
            'header' => 'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.group',
            'items' => [
                // View only - enables feature visibility without any actions
                self::PERMISSION_VIEW_ONLY => [
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.view_only',
                    'actions-eye',
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.view_only.description',
                ],
                // Full access - grants visibility and all permissions at once
                self::PERMISSION_CONTENT_STATUS => [
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.content_status',
                    'actions-check-circle-alt',
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.content_status.description',
                ],
                // Status permissions
                self::PERMISSION_STATUS_CHANGE => [
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.status_change',
                    'actions-document-edit-access',
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.status_change.description',
                ],
                self::PERMISSION_STATUS_UNSET => [
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.status_unset',
                    'actions-close',
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.status_unset.description',
                ],
                // Comment permissions
                self::PERMISSION_COMMENT_CREATE => [
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.comment_create',
                    'actions-plus',
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.comment_create.description',
                ],
                self::PERMISSION_COMMENT_EDIT_OWN => [
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.comment_edit_own',
                    'actions-open',
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.comment_edit_own.description',
                ],
                self::PERMISSION_COMMENT_EDIT_FOREIGN => [
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.comment_edit_foreign',
                    'actions-open',
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.comment_edit_foreign.description',
                ],
                self::PERMISSION_COMMENT_RESOLVE => [
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.comment_resolve',
                    'actions-check-circle',
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.comment_resolve.description',
                ],
                self::PERMISSION_COMMENT_DELETE_OWN => [
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.comment_delete_own',
                    'actions-delete',
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.comment_delete_own.description',
                ],
                self::PERMISSION_COMMENT_DELETE_FOREIGN => [
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.comment_delete_foreign',
                    'actions-delete',
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.comment_delete_foreign.description',
                ],
                // Assignment permissions
                self::PERMISSION_ASSIGN_SELF => [
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.assign_self',
                    'actions-user',
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.assign_self.description',
                ],
                self::PERMISSION_ASSIGN_OTHERS => [
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.assign_others',
                    'actions-user',
                    'LLL:EXT:'.self::EXT_KEY.'/Resources/Private/Language/locallang_db.xlf:permission.assign_others.description',
                ],
            ],
        ];
    }

    public static function registerToolbarItems(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['BE']['toolbarItems'][] = NotificationToolbarItem::class;
    }
}

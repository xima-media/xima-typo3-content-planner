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

return [
    'ximatypo3contentplanner_latestrecords' => [
        'path' => '/content-planner/latest-records',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\RecordController::class.'::latestAction',
    ],
    'ximatypo3contentplanner_comments' => [
        'path' => '/content-planner/comments',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\RecordController::class.'::commentsAction',
    ],
    'ximatypo3contentplanner_modalcontext' => [
        'path' => '/content-planner/modal-context',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\RecordModalController::class.'::contextAction',
    ],
    'ximatypo3contentplanner_modalstatus' => [
        'path' => '/content-planner/modal-status',
        'methods' => ['POST'],
        'target' => Xima\XimaTypo3ContentPlanner\Controller\RecordModalController::class.'::statusAction',
    ],
    'ximatypo3contentplanner_state' => [
        'path' => '/content-planner/state',
        'methods' => ['POST'],
        'target' => Xima\XimaTypo3ContentPlanner\Controller\StateController::class.'::changeAction',
    ],
    'ximatypo3contentplanner_assignees' => [
        'path' => '/content-planner/assignees',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\RecordController::class.'::assigneeSelectionAction',
    ],
    'ximatypo3contentplanner_watchers' => [
        'path' => '/content-planner/watchers',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\WatcherController::class.'::watchersAction',
    ],
    'ximatypo3contentplanner_mentions_suggest' => [
        'path' => '/content-planner/mentions/suggest',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\MentionController::class.'::suggestAction',
    ],
    'ximatypo3contentplanner_mentions_profile' => [
        'path' => '/content-planner/mentions/profile',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\MentionController::class.'::profileAction',
    ],
    'ximatypo3contentplanner_watch_toggle' => [
        'path' => '/content-planner/watch/toggle',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\WatcherController::class.'::toggleAction',
    ],
    'ximatypo3contentplanner_watch_mute' => [
        'path' => '/content-planner/watch/mute',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\WatcherController::class.'::muteAction',
    ],
    'ximatypo3contentplanner_message' => [
        'path' => '/content-planner/message',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\ProxyController::class.'::messageAction',
    ],
    'ximatypo3contentplanner_usersetting' => [
        'path' => '/content-planner/user-setting',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\RecordController::class.'::userSettingAction',
    ],
    'ximatypo3contentplanner_commenteditor' => [
        'path' => '/content-planner/comment-editor',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\CommentEditorController::class.'::commentEditorAction',
    ],
    'ximatypo3contentplanner_commentsave' => [
        'path' => '/content-planner/comment-save',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\CommentEditorController::class.'::commentSaveAction',
    ],
    'ximatypo3contentplanner_notifications' => [
        'path' => '/content-planner/notifications',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\NotificationController::class.'::listAction',
    ],
    'ximatypo3contentplanner_notifications_read' => [
        'path' => '/content-planner/notifications/read',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\NotificationController::class.'::markReadAction',
    ],
    'ximatypo3contentplanner_notifications_read_all' => [
        'path' => '/content-planner/notifications/read-all',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\NotificationController::class.'::markAllReadAction',
    ],
    'ximatypo3contentplanner_commenttodotoggle' => [
        'path' => '/content-planner/comment-todo-toggle',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\CommentEditorController::class.'::commentToggleTodoAction',
    ],
    'ximatypo3contentplanner_statusmove' => [
        'path' => '/content-planner/status-move',
        'target' => Xima\XimaTypo3ContentPlanner\Controller\Backend\StatusModuleController::class.'::moveAction',
    ],
];

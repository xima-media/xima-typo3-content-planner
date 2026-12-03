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

namespace Xima\XimaTypo3ContentPlanner\Domain\Model\Dto;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Status;
use Xima\XimaTypo3ContentPlanner\Utility\Data\{CommentLinkUtility, ContentUtility, DiffUtility, MentionUtility};
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Rendering\IconUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Routing\UrlUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

use function count;
use function is_array;

/**
 * CommentItem.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class CommentItem
{
    /** @var array<string, mixed> */
    public array $data = [];

    /** @var CommentItem[] */
    public array $replies = [];

    /** @var array<string, mixed>|bool */
    public array|bool $relatedRecord = [];

    public ?Status $status = null;

    /**
     * CP-29 (#328): true for a comment that sits on a child record rather than on the record
     * whose comment view is being rendered. Child comments are listed inline among the record's
     * own, so this is what tells the Comment partial to add the marker (status, record type and
     * the jump link) that says which element the comment actually belongs to.
     */
    public bool $foreignRecord = false;

    private bool $relatedRecordResolved = false;

    /**
     * @param array<string, mixed> $row
     */
    public static function create(array $row): static
    {
        $item = new self();
        $item->data = $row;

        return $item;
    }

    /**
     * Whether this comment sits on a record other than the given one - the condition for the
     * record marker when a comment is rendered inside another record's list (CP-29, #328). An
     * empty table means there is no list context at all, so the comment is never foreign.
     */
    public function isForeignTo(string $table, int $uid): bool
    {
        if ('' === $table) {
            return false;
        }

        return $this->data['foreign_table'] !== $table || (int) $this->data['foreign_uid'] !== $uid;
    }

    public function getTitle(): string
    {
        return match ($this->data['foreign_table']) {
            'sys_file_metadata' => $this->getTitleForFile(),
            Configuration::TABLE_FOLDER => $this->getTitleForFolder(),
            default => ExtensionUtility::getTitle(ExtensionUtility::getTitleField($this->data['foreign_table']), $this->getRelatedRecord()),
        };
    }

    /**
     * @return array<string, mixed>|bool
     */
    public function getRelatedRecord(): array|bool
    {
        if ($this->relatedRecordResolved) {
            return $this->relatedRecord;
        }

        if ([] === $this->relatedRecord || false === $this->relatedRecord) {
            $this->relatedRecord = ContentUtility::getExtensionRecord($this->data['foreign_table'], (int) $this->data['foreign_uid']) ?? false;
        }

        if (!PermissionUtility::checkAccessForRecord($this->data['foreign_table'], $this->relatedRecord)) {
            $this->relatedRecord = false;
        }
        $this->relatedRecordResolved = true;

        return $this->relatedRecord;
    }

    public function getStatusIcon(): string
    {
        $record = $this->getRelatedRecord();
        if (!is_array($record)) {
            return IconUtility::getIconByStatusUid(0);
        }

        return IconUtility::getIconByStatusUid((int) $record[Configuration::FIELD_STATUS]);
    }

    public function getRecordIcon(): string
    {
        $record = $this->getRelatedRecord();
        if (!is_array($record)) {
            return '';
        }

        return IconUtility::getIconByRecord($this->data['foreign_table'], $record);
    }

    public function getRecordLink(): string
    {
        return UrlUtility::getRecordLink($this->data['foreign_table'], (int) $this->data['foreign_uid']);
    }

    /**
     * Mentions are resolved first, so the teaser carries the mentioned user's current display name
     * instead of the name persisted in the marker.
     */
    public function getPlainText(): string
    {
        $html = preg_replace('#</(?:p|div|li|tr|td|th|h[1-6])>|<br\s*/?>#i', '$0 ', MentionUtility::renderContentWithMentions((string) $this->data['content'])) ?? '';
        $text = html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    public function getAuthorName(): string
    {
        return ContentUtility::getBackendUsernameById((int) $this->data['author']);
    }

    /**
     * Rendered comment content (issue #305): every persisted @-mention marker is refreshed to
     * the mentioned user's *current* display name and turned into the profile-card trigger -
     * see {@see MentionUtility} for the storage contract. Safe to call on content with no
     * mentions at all, returned unchanged.
     */
    public function getContent(): string
    {
        return CommentLinkUtility::resolveLinks(MentionUtility::renderContentWithMentions((string) ($this->data['content'] ?? '')));
    }

    public function getTimeAgo(): string
    {
        return DiffUtility::timeAgo($this->data['crdate']);
    }

    public function getEditUri(): string
    {
        return UrlUtility::getEditCommentUrl((int) $this->data['uid']);
    }

    public function getResolvedUri(): string
    {
        return UrlUtility::getResolvedCommentUrl((int) $this->data['uid'], $this->isResolved());
    }

    public function getDeleteUri(): string
    {
        return UrlUtility::getDeleteCommentUrl((int) $this->data['uid']);
    }

    public function getShareUri(): string
    {
        return UrlUtility::getShareUrl(
            $this->data['foreign_table'],
            (int) $this->data['foreign_uid'],
            (int) $this->data['uid'],
        );
    }

    public function getReplyUri(): string
    {
        return UrlUtility::getNewCommentUrl(
            $this->data['foreign_table'],
            (int) $this->data['foreign_uid'],
            (int) $this->data['uid'],
        );
    }

    public function isEdited(): bool
    {
        return (bool) $this->data['edited'];
    }

    public function isResolved(): bool
    {
        return $this->data['resolved_date'] > 0;
    }

    public function getResolvedUser(): string
    {
        if (!$this->isResolved()) {
            return '';
        }

        return ContentUtility::getBackendUsernameById((int) $this->data['resolved_user']);
    }

    public function getResolvedDate(): int
    {
        return (int) $this->data['resolved_date'];
    }

    /**
     * Check if the current user can edit this comment.
     */
    public function getCanCurrentUserEdit(): bool
    {
        return PermissionUtility::canEditComment($this->data);
    }

    /**
     * Check if the current user can delete this comment.
     */
    public function getCanCurrentUserDelete(): bool
    {
        return PermissionUtility::canDeleteComment($this->data);
    }

    /**
     * Check if the current user can resolve this comment.
     */
    public function getCanCurrentUserResolve(): bool
    {
        return PermissionUtility::canResolveComment();
    }

    public function getParentUid(): int
    {
        return (int) ($this->data['parent_uid'] ?? 0);
    }

    /**
     * @return CommentItem[]
     */
    public function getReplies(): array
    {
        return $this->replies;
    }

    public function getReplyCount(): int
    {
        return count($this->replies);
    }

    public function getLastReplyTimeAgo(): string
    {
        if ([] === $this->replies) {
            return '';
        }

        $latestCrdate = 0;
        foreach ($this->replies as $reply) {
            $crdate = (int) $reply->data['crdate'];
            if ($crdate > $latestCrdate) {
                $latestCrdate = $crdate;
            }
        }

        return DiffUtility::timeAgo($latestCrdate);
    }

    private function getTitleForFile(): string
    {
        $record = $this->getRelatedRecord();
        if (!is_array($record) || !isset($record['file'])) {
            return BackendUtility::getNoRecordTitle();
        }

        $fileRecord = BackendUtility::getRecord('sys_file', (int) $record['file'], 'name');

        return is_array($fileRecord) && isset($fileRecord['name'])
            ? $fileRecord['name']
            : BackendUtility::getNoRecordTitle();
    }

    private function getTitleForFolder(): string
    {
        $record = $this->getRelatedRecord();
        if (!is_array($record) || !isset($record['folder_identifier'])) {
            return BackendUtility::getNoRecordTitle();
        }

        return self::extractFolderName($record['folder_identifier']);
    }

    /**
     * Extract the folder name from a full path identifier.
     * E.g., "/user_upload/subfolder/" becomes "subfolder".
     */
    private static function extractFolderName(string $path): string
    {
        $path = rtrim($path, '/');
        $segments = explode('/', $path);

        return end($segments) ?: $path;
    }
}

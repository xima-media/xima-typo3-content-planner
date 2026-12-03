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

use Doctrine\DBAL\Exception;
use JsonException;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\DataHandling\History\RecordHistoryStore;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\BackendUserRepository;
use Xima\XimaTypo3ContentPlanner\Utility\Data\{ContentUtility, DiffUtility};
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Rendering\IconUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Routing\UrlUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

use function array_key_exists;
use function is_array;
use function is_string;

/**
 * HistoryItem.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class HistoryItem
{
    /** @var array<string, mixed> */
    public array $data = [];

    /** @var array<string, mixed>|bool|null */
    public array|bool|null $relatedRecord = [];

    private bool $relatedRecordResolved = false;

    /**
     * @param array<string, mixed> $sysHistoryRow
     */
    public static function create(array $sysHistoryRow): static
    {
        $item = new self();
        $item->data = $sysHistoryRow;
        $item->data['raw_history'] = $item->getRawHistoryData();

        return $item;
    }

    public function getAssignedToCurrentUser(): bool
    {
        if (!ExtensionUtility::isFeatureEnabled(Configuration::FEATURE_CURRENT_ASSIGNEE_HIGHLIGHT)) {
            return false;
        }

        $record = ContentUtility::getExtensionRecord($this->data['tablename'], (int) $this->data['recuid']);

        if (null === $record) {
            return false;
        }

        if (Configuration::TABLE_COMMENT === $this->data['tablename'] && array_key_exists('foreign_table', $this->data['raw_history']) && array_key_exists('foreign_uid', $this->data['raw_history'])) {
            $record = ContentUtility::getExtensionRecord($this->data['raw_history']['foreign_table'], (int) $this->data['raw_history']['foreign_uid']);
        }

        if (null === $record || !array_key_exists(Configuration::FIELD_ASSIGNEE, $record)) {
            return false;
        }

        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];

        return ((int) $record[Configuration::FIELD_ASSIGNEE]) === (int) ($backendUser->user['uid'] ?? 0);
    }

    public function getPid(): int
    {
        return (int) $this->data['recuid'];
    }

    public function getTitle(): string
    {
        return match ($this->data['relatedRecordTablename'] ?? '') {
            'sys_file_metadata' => $this->getTitleForFile(),
            Configuration::TABLE_FOLDER => $this->getTitleForFolder(),
            default => ExtensionUtility::getTitle(ExtensionUtility::getTitleField($this->data['relatedRecordTablename']), $this->getRelatedRecord()),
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
            $this->loadRelatedRecord();
        }

        $table = $this->data['relatedRecordTablename'] ?? $this->data['tablename'];
        // A comment row also shows the comment itself, so the comment table has to be readable as well
        $granted = PermissionUtility::checkAccessForRecord($table, $this->relatedRecord)
            && ($table === $this->data['tablename'] || PermissionUtility::checkAccessForRecord($this->data['tablename'], $this->relatedRecord));
        if (!$granted) {
            $this->relatedRecord = false;
        }
        $this->relatedRecordResolved = true;

        return $this->relatedRecord;
    }

    public function getRecordLink(): string
    {
        return UrlUtility::getRecordLink($this->data['relatedRecordTablename'], (int) $this->getRelatedRecord()['uid']);
    }

    public function getStatus(): ?string
    {
        $status = ContentUtility::getStatus((int) $this->getRelatedRecord()[Configuration::FIELD_STATUS]);

        return $status?->getTitle();
    }

    public function getStatusIcon(): string
    {
        return IconUtility::getIconByStatusUid((int) $this->getRelatedRecord()[Configuration::FIELD_STATUS], true);
    }

    public function getRecordIcon(): string
    {
        return IconUtility::getIconByRecord($this->data['relatedRecordTablename'], $this->getRelatedRecord(), true);
    }

    public function getTimeAgo(): string
    {
        return DiffUtility::timeAgo($this->data['tstamp']);
    }

    public function getUser(): string
    {
        if ('_cli_' === ($this->data['username'] ?? null)) {
            return GeneralUtility::makeInstance(BackendUserRepository::class)->getSystemLabel();
        }

        $realName = $this->data['realName'] ?? '';

        if (is_string($realName) && '' !== $realName) {
            return $realName.' ('.$this->data['username'].')';
        }

        return $this->data['username'];
    }

    public function getChangeTypeIcon(): string
    {
        if (Configuration::TABLE_COMMENT === $this->data['tablename']) {
            return IconUtility::getIconByIdentifier('content-planner-message-circle');
        }

        if (ExtensionUtility::isRegisteredRecordTable($this->data['tablename'])) {
            return match (array_key_first($this->data['raw_history']['newRecord'])) {
                Configuration::FIELD_STATUS => IconUtility::getIconByStatusUid((int) $this->data['raw_history']['newRecord'][Configuration::FIELD_STATUS], true),
                Configuration::FIELD_ASSIGNEE => IconUtility::getIconByIdentifier('content-planner-user-circle'),
                default => IconUtility::getIconByIdentifier('content-planner-edit'),
            };
        }

        return IconUtility::getIconByIdentifier('content-planner-edit');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getRawHistoryData(): ?array
    {
        if (!isset($this->data['history_data']) || !is_string($this->data['history_data']) || '' === $this->data['history_data']) {
            return null;
        }

        try {
            return json_decode($this->data['history_data'], true, 512, \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    public function getHistoryData(): string|bool
    {
        $data = $this->getRawHistoryData();
        $tablename = $this->data['tablename'];
        $actiontype = (int) $this->data['actiontype'];

        /*
        * ToDo: Add more cases for different actions
        */
        if (ExtensionUtility::isRegisteredRecordTable($tablename) && RecordHistoryStore::ACTION_MODIFY === $actiontype) {
            return DiffUtility::checkRecordDiff($data, $actiontype);
        }

        if (Configuration::TABLE_COMMENT === $tablename) {
            return DiffUtility::checkCommendDiff($data, $actiontype);
        }

        return false;
    }

    private function getTitleForFile(): string
    {
        $record = $this->getRelatedRecord();
        if (!is_array($record) || !isset($record['file'])) {
            return ExtensionUtility::getTitle('file', $record);
        }

        $fileRecord = ContentUtility::getExtensionRecord('sys_file', (int) $record['file']);

        return is_array($fileRecord) && isset($fileRecord['name'])
            ? $fileRecord['name']
            : ExtensionUtility::getTitle('file', $record);
    }

    private function getTitleForFolder(): string
    {
        $record = $this->getRelatedRecord();
        if (!is_array($record) || !isset($record['folder_identifier'])) {
            return ExtensionUtility::getTitle('folder_identifier', $record);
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

    private function loadRelatedRecord(): void
    {
        match ($this->data['tablename']) {
            'pages' => $this->loadPageRecord(),
            Configuration::TABLE_COMMENT => $this->loadCommentRelatedRecord(),
            default => $this->loadDefaultRecord(),
        };
    }

    private function loadPageRecord(): void
    {
        $this->data['relatedRecordTablename'] = 'pages';
        $this->relatedRecord = ContentUtility::getPage((int) $this->data['recuid']);
    }

    private function loadCommentRelatedRecord(): void
    {
        $foreignData = $this->resolveForeignDataFromComment();
        if (null === $foreignData) {
            $this->relatedRecord = [];

            return;
        }

        $this->data['relatedRecordTablename'] = $foreignData['table'];
        $this->relatedRecord = ContentUtility::getExtensionRecord($foreignData['table'], $foreignData['uid']);
    }

    private function loadDefaultRecord(): void
    {
        $this->data['relatedRecordTablename'] = $this->data['tablename'];
        $this->relatedRecord = ContentUtility::getExtensionRecord($this->data['tablename'], (int) $this->data['recuid']);
    }

    /**
     * @return array{table: string, uid: int}|null
     *
     * @throws Exception
     */
    private function resolveForeignDataFromComment(): ?array
    {
        if (
            null !== $this->data['raw_history']
            && array_key_exists('foreign_table', $this->data['raw_history'])
            && array_key_exists('foreign_uid', $this->data['raw_history'])
            && $this->data['raw_history']['foreign_table']
            && $this->data['raw_history']['foreign_uid']
        ) {
            return [
                'table' => $this->data['raw_history']['foreign_table'],
                'uid' => (int) $this->data['raw_history']['foreign_uid'],
            ];
        }

        $comment = ContentUtility::getComment((int) $this->data['recuid']);
        if (!$comment) {
            return null;
        }

        return [
            'table' => $comment['foreign_table'],
            'uid' => (int) $comment['foreign_uid'],
        ];
    }
}

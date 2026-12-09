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

/**
 * RecordState.
 *
 * Planning state of one record: its status and assignee plus who set them and when.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final readonly class RecordState
{
    public ?int $status;
    public ?int $assignee;

    /**
     * Status and assignee 0 mean "none" in the legacy columns, so they are stored as null.
     */
    public function __construct(
        public string $table,
        public int $uid,
        ?int $status = null,
        ?int $assignee = null,
        public int $changedAt = 0,
        public int $changedBy = 0,
        public int $assignedAt = 0,
        public int $assignedBy = 0,
    ) {
        $this->status = $status ?: null;
        $this->assignee = $assignee ?: null;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['tablename'],
            (int) $row['record_uid'],
            null === $row['status'] ? null : (int) $row['status'],
            null === $row['assignee'] ? null : (int) $row['assignee'],
            (int) $row['changed_at'],
            (int) $row['changed_by'],
            (int) $row['assigned_at'],
            (int) $row['assigned_by'],
        );
    }

    public function withoutStatus(int $changedAt): self
    {
        return new self($this->table, $this->uid, null, $this->assignee, $changedAt, 0, $this->assignedAt, $this->assignedBy);
    }

    public function isEmpty(): bool
    {
        return null === $this->status && null === $this->assignee;
    }
}

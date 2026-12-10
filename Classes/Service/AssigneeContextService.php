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
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{BackendUserRepository, RecordStateRepository};
use Xima\XimaTypo3ContentPlanner\Utility\Data\ContentUtility;

use function is_array;

/**
 * AssigneeContextService.
 *
 * Describes a record's current assignee for the assignee tab of the record modal: who it is and,
 * when the state knows it, since when and by whom the assignment was made.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class AssigneeContextService
{
    public function __construct(
        private readonly BackendUserRepository $backendUserRepository,
        private readonly RecordStateRepository $recordStateRepository,
    ) {}

    /**
     * @return array{uid: int, name: string, shortName: string, since: int|null, by: string}|null
     *
     * @throws Exception
     */
    public function describe(string $table, int $uid, int $assignee): ?array
    {
        if ($assignee <= 0) {
            return null;
        }

        $user = $this->backendUserRepository->findByUid($assignee);
        if (!is_array($user)) {
            return null;
        }

        $state = $this->recordStateRepository->find($table, $uid);
        $assignment = null !== $state && $state->assignee === $assignee && $state->assignedAt > 0 ? $state : null;
        $author = null === $assignment || $assignment->assignedBy <= 0 ? false : $this->backendUserRepository->findByUid($assignment->assignedBy);

        return [
            'uid' => $assignee,
            'name' => ContentUtility::generateDisplayName($user),
            'shortName' => ContentUtility::generateShortDisplayName($user),
            'since' => $assignment?->assignedAt,
            'by' => is_array($author) ? ContentUtility::generateDisplayName($author) : '',
        ];
    }
}

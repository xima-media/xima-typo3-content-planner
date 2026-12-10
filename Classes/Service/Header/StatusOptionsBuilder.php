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

namespace Xima\XimaTypo3ContentPlanner\Service\Header;

use Xima\XimaTypo3ContentPlanner\Domain\Repository\StatusRepository;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

/**
 * StatusOptionsBuilder.
 *
 * The statuses a record can be switched to from the status of the banner or the content element
 * strip: every status the user may set, the current one marked, and whether the status can be
 * removed. The menu posts the change like the doc header dropdown does (record-list-status.js).
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class StatusOptionsBuilder
{
    public function __construct(
        private readonly StatusRepository $statusRepository,
    ) {}

    /**
     * @return array{statuses: list<array{uid: int, title: string, icon: string, current: bool}>, canReset: bool}
     */
    public function build(int $currentStatusUid): array
    {
        if (!PermissionUtility::canChangeStatus()) {
            return ['statuses' => [], 'canReset' => false];
        }

        $statuses = [];
        foreach ($this->statusRepository->findAll() as $status) {
            if (!PermissionUtility::isStatusAllowedForUser($status->getUid())) {
                continue;
            }

            $statuses[] = [
                'uid' => $status->getUid(),
                'title' => $status->getTitle(),
                'icon' => $status->getColoredIcon(),
                'current' => $status->getUid() === $currentStatusUid,
            ];
        }

        return [
            'statuses' => $statuses,
            'canReset' => $currentStatusUid > 0 && PermissionUtility::canUnsetStatus(),
        ];
    }
}

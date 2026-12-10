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

namespace Xima\XimaTypo3ContentPlanner\Service\SelectionBuilder;

use Psr\Http\Message\{ServerRequestInterface, UriInterface};
use TYPO3\CMS\Backend\Routing\Exception\RouteNotFoundException;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Status;

/**
 * SelectionUriBuilder.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class SelectionUriBuilder
{
    public function __construct(
        private readonly UriBuilder $uriBuilder,
    ) {}

    /**
     * @throws RouteNotFoundException
     */
    public function buildUriForFolderStatusChange(string $combinedIdentifier, ?Status $status): UriInterface
    {
        /** @var ServerRequestInterface $request */
        $request = $GLOBALS['TYPO3_REQUEST'];
        $currentFolderId = $request->getQueryParams()['id'] ?? '';

        return $this->uriBuilder->buildUriFromRoute(
            'ximatypo3contentplanner_folder_status_update',
            [
                'identifier' => $combinedIdentifier,
                'status' => $status instanceof Status ? $status->getUid() : 0,
                'redirect' => (string) $this->uriBuilder->buildUriFromRoute(
                    'ximatypo3contentplanner_message',
                    [
                        'redirect' => (string) $this->uriBuilder->buildUriFromRoute('media_management', ['id' => $currentFolderId]),
                        'message' => $status instanceof Status ? 'status.changed' : 'status.reset',
                    ],
                ),
            ],
        );
    }
}

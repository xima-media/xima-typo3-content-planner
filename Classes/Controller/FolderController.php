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

namespace Xima\XimaTypo3ContentPlanner\Controller;

use Doctrine\DBAL\Exception;
use InvalidArgumentException;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\{JsonResponse, RedirectResponse};
use TYPO3\CMS\Core\Resource\Exception\InsufficientFolderAccessPermissionsException;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{BackendUserRepository, FolderStatusRepository};
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

use function in_array;
use function is_array;

/**
 * FolderController.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class FolderController extends ActionController
{
    public function __construct(
        private readonly FolderStatusRepository $folderStatusRepository,
        private readonly ResourceFactory $resourceFactory,
        private readonly BackendUserRepository $backendUserRepository,
    ) {}

    /**
     * Update or create folder status.
     *
     * @throws Exception
     */
    public function updateStatusAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!ExtensionUtility::isFilelistSupportEnabled()) {
            return new JsonResponse(['error' => 'Filelist support is not enabled'], 403);
        }

        // Support both GET (from links) and POST (from AJAX) requests
        $body = $request->getParsedBody() ?? [];
        $query = $request->getQueryParams();
        $identifier = $body['identifier'] ?? $query['identifier'] ?? null;
        $statusValue = $body['status'] ?? $query['status'] ?? null;
        $status = null !== $statusValue ? (int) $statusValue : null;
        $assignee = is_array($body) && isset($body['assignee']) ? (int) $body['assignee'] : null;
        $redirect = $query['redirect'] ?? null;

        if (null === $identifier || '' === $identifier) {
            return new JsonResponse(['error' => 'Missing folder identifier'], 400);
        }

        // Convert status 0 to null (reset)
        if (0 === $status) {
            $status = null;
        }

        if (!$this->isChangeAllowed($status, $assignee)) {
            return new JsonResponse(['error' => 'Insufficient permissions'], 403);
        }

        $errorResponse = $this->validateFolderAndAssignee($identifier, $assignee);
        if (null !== $errorResponse) {
            return $errorResponse;
        }

        try {
            $uid = $this->folderStatusRepository->createOrUpdate($identifier, $status, $assignee);
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 400);
        }

        return $this->buildSuccessResponse($uid, $identifier, $redirect);
    }

    /**
     * Rejects unknown or unreadable folders and assignees that are not assignable.
     *
     * @throws Exception
     */
    private function validateFolderAndAssignee(string $identifier, ?int $assignee): ?JsonResponse
    {
        try {
            $folder = $this->resourceFactory->getFolderObjectFromCombinedIdentifier($identifier);
        } catch (InsufficientFolderAccessPermissionsException) {
            return new JsonResponse(['error' => 'Access denied'], 403);
        } catch (\Exception) {
            return new JsonResponse(['error' => 'Folder not found'], 404);
        }

        if (!$folder->checkActionPermission('read')) {
            return new JsonResponse(['error' => 'Access denied'], 403);
        }

        if (null !== $assignee && $assignee > 0 && !$this->isAssignable($assignee)) {
            return new JsonResponse(['error' => 'Invalid assignee'], 400);
        }

        return null;
    }

    /**
     * @throws Exception
     */
    private function isAssignable(int $userUid): bool
    {
        $assignableUids = array_map(
            static fn (array $user): int => (int) $user['uid'],
            $this->backendUserRepository->findAllWithPermission(),
        );

        return in_array($userUid, $assignableUids, true);
    }

    /**
     * Redirects when a valid local redirect URL is provided, returns JSON otherwise.
     */
    private function buildSuccessResponse(int $uid, string $identifier, ?string $redirect): ResponseInterface
    {
        $redirect = null !== $redirect ? GeneralUtility::sanitizeLocalUrl($redirect) : '';
        if ('' !== $redirect) {
            return new RedirectResponse($redirect);
        }

        return new JsonResponse([
            'success' => true,
            'uid' => $uid,
            'identifier' => $identifier,
        ]);
    }

    /**
     * Verify the current backend user is allowed to perform the requested status/assignee change.
     */
    private function isChangeAllowed(?int $status, ?int $assignee): bool
    {
        if (!PermissionUtility::checkContentStatusVisibility()) {
            return false;
        }

        $statusAllowed = null === $status
            ? PermissionUtility::canUnsetStatus()
            : PermissionUtility::canChangeStatus($status);
        if (!$statusAllowed) {
            return false;
        }

        if (null !== $assignee && $assignee > 0) {
            /** @var BackendUserAuthentication $backendUser */
            $backendUser = $GLOBALS['BE_USER'];
            $currentUserId = (int) ($backendUser->user['uid'] ?? 0);

            return $assignee === $currentUserId
                ? PermissionUtility::canAssignSelf()
                : PermissionUtility::canAssignOthers();
        }

        return true;
    }
}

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
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Extbase\Mvc\Controller\ActionController;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{BackendUserRepository, RecordRepository};
use Xima\XimaTypo3ContentPlanner\Service\WatcherService;
use Xima\XimaTypo3ContentPlanner\Utility\Data\ContentUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Rendering\{IconUtility, ViewUtility};
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

use function count;
use function is_array;
use function is_string;
use function str_contains;

/**
 * MentionController.
 *
 * AJAX backend for the @-mention suggestion feed (issue #305): a pragmatic approximation of "BE
 * users with access to the record" - every content-planner-permitted user
 * ({@see BackendUserRepository::findAllWithPermission()}), the same pool
 * {@see RecordController::assigneeSelectionAction()} already offers for assignment - rather than
 * exact per-record permission resolution (groups/mounts/page permissions), which the issue
 * explicitly defers as too expensive to evaluate for every keystroke of a live suggestion feed.
 *
 * Response contract for {@see self::suggestAction()} (`{result: list<{id, uid, name}>}`) is what
 * comment-mention.js feeds into its Mention plugin's `feed` callback: `id` is what CKEditor5's
 * Mention plugin itself requires (a string beginning with the marker character), `uid`/`name`
 * are this extension's own additions for building the persisted marker
 * ({@see \Xima\XimaTypo3ContentPlanner\Utility\Data\MentionUtility}) and the visible label.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
class MentionController extends ActionController
{
    /**
     * Caps one suggestion response, matching typical mention-feed UX (a short, scrollable
     * dropdown) and avoiding turning this endpoint into a full user-directory listing.
     */
    private const MAX_SUGGESTIONS = 10;

    public function __construct(
        private readonly RecordRepository $recordRepository,
        private readonly BackendUserRepository $backendUserRepository,
        private readonly WatcherService $watcherService,
    ) {}

    /**
     * @throws Exception
     */
    public function suggestAction(ServerRequestInterface $request): ResponseInterface
    {
        $table = (string) ($request->getQueryParams()['table'] ?? '');
        $uid = (int) ($request->getQueryParams()['uid'] ?? 0);
        $term = (string) ($request->getQueryParams()['term'] ?? '');

        if ('' === $table || 0 === $uid) {
            return new JsonResponse(['error' => 'Missing required parameters'], 400);
        }

        if (!PermissionUtility::checkContentStatusVisibility() || !PermissionUtility::canCreateComment()) {
            return new JsonResponse(['error' => 'Access denied'], 403);
        }

        $record = $this->recordRepository->findByUid($table, $uid, true);
        if (!is_array($record)) {
            return new JsonResponse(['error' => 'Record not found'], 404);
        }

        if (!PermissionUtility::checkAccessForRecord($table, $record)) {
            return new JsonResponse(['error' => 'Access denied'], 403);
        }

        return new JsonResponse(['result' => $this->buildSuggestions($term)]);
    }

    /**
     * Profile card behind a rendered mention (see {@see \Xima\XimaTypo3ContentPlanner\Utility\Data\MentionUtility}).
     * Fetched on first hover/focus rather than baked into the comment HTML, so a card that
     * nobody opens never puts the mentioned user's contact details on the page at all.
     *
     * The uid is resolved against {@see BackendUserRepository::findAllWithPermission()} - the
     * same pool {@see self::suggestAction()} suggests from - so this stays a lookup for users
     * who are already mentionable, not a general be_users directory keyed by uid.
     *
     * @throws Exception
     */
    public function profileAction(ServerRequestInterface $request): ResponseInterface
    {
        if (!PermissionUtility::checkContentStatusVisibility()) {
            return new JsonResponse(['error' => 'Access denied'], 403);
        }

        $uid = (int) ($request->getQueryParams()['uid'] ?? 0);
        if ($uid <= 0) {
            return new JsonResponse(['error' => 'Missing required parameters'], 400);
        }

        $user = $this->findMentionableUser($uid);
        if (null === $user) {
            return new JsonResponse(['error' => 'User not found'], 404);
        }

        return new JsonResponse(['result' => ViewUtility::render(
            'Default/MentionCard.html',
            [
                'avatar' => IconUtility::getAvatarByUser($user, 32),
                'name' => ContentUtility::generateDisplayName($user),
                'username' => (string) ($user['username'] ?? ''),
                // be_users e-mail addresses are not something TYPO3 shows a non-admin anywhere
                // else, so the card does not become the one place that leaks them.
                'email' => $this->getBackendUser()->isAdmin() ? (string) ($user['email'] ?? '') : '',
                'watchState' => $this->resolveWatchState($request, $uid),
            ],
        )]);
    }

    /**
     * Whether the mentioned person watches the record the comment is on, so the card can say
     * if they get notified about it. Empty when the card is shown without a record.
     *
     * @throws Exception
     */
    private function resolveWatchState(ServerRequestInterface $request, int $uid): string
    {
        $table = (string) ($request->getQueryParams()['table'] ?? '');
        $recordUid = (int) ($request->getQueryParams()['record'] ?? 0);
        if ('' === $table || $recordUid <= 0 || !$this->watcherService->isWatchable($table)) {
            return '';
        }

        return $this->watcherService->isWatching($table, $recordUid, $uid) ? 'watching' : 'notWatching';
    }

    /**
     * @return array<string, mixed>|null
     *
     * @throws Exception
     */
    private function findMentionableUser(int $uid): ?array
    {
        foreach ($this->backendUserRepository->findAllWithPermission() as $user) {
            if ((int) $user['uid'] === $uid) {
                // The permission list only carries the display fields, the card needs the avatar and the address too
                $contact = $this->backendUserRepository->findContactByUid($uid);

                return is_array($contact) ? $contact : null;
            }
        }

        return null;
    }

    /**
     * @return list<array{id: string, uid: int, name: string}>
     */
    private function buildSuggestions(string $term): array
    {
        $term = mb_strtolower(trim($term));
        $suggestions = [];

        foreach ($this->backendUserRepository->findAllWithPermission() as $user) {
            if ('' !== $term && !$this->matchesTerm($user, $term)) {
                continue;
            }

            $suggestions[] = [
                'id' => '@'.$user['username'],
                'uid' => (int) $user['uid'],
                'name' => ContentUtility::generateDisplayName($user),
            ];

            if (count($suggestions) >= self::MAX_SUGGESTIONS) {
                break;
            }
        }

        return $suggestions;
    }

    /**
     * @param array<string, mixed> $user
     */
    private function matchesTerm(array $user, string $term): bool
    {
        $username = is_string($user['username'] ?? null) ? $user['username'] : '';
        $realName = is_string($user['realName'] ?? null) ? $user['realName'] : '';

        return str_contains(mb_strtolower($username.' '.$realName), $term);
    }

    private function getBackendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }
}

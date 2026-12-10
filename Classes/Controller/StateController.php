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
use TYPO3\CMS\Core\Http\JsonResponse;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{RecordRepository, StatusRepository};
use Xima\XimaTypo3ContentPlanner\Service\RecordStateChanger;
use Xima\XimaTypo3ContentPlanner\Utility\ExtensionUtility;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

use function array_key_exists;
use function is_array;
use function is_int;
use function is_scalar;
use function preg_match;

/**
 * StateController.
 *
 * Changes status and assignee of a record. Replaces the links to the DataHandler route that the
 * menus and header buttons used to carry.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final readonly class StateController
{
    public function __construct(
        private RecordRepository $recordRepository,
        private StatusRepository $statusRepository,
        private RecordStateChanger $recordStateChanger,
    ) {}

    /**
     * Body: table, uid and at least one of status and assignee. A value of 0 clears it, a key that
     * is missing leaves the value as it is.
     *
     * @throws Exception
     */
    public function changeAction(ServerRequestInterface $request): ResponseInterface
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $table = (string) ($body['table'] ?? '');
        $uid = (int) ($body['uid'] ?? 0);
        $status = $this->intOrFalse($body, 'status');
        $assignee = $this->intOrFalse($body, 'assignee');

        $rejection = $this->reject($table, $uid, $status, $assignee);
        if ($rejection instanceof JsonResponse) {
            return $rejection;
        }

        if (!$this->recordStateChanger->change($table, $uid, 0 === $status ? null : $status, 0 === $assignee ? null : $assignee)) {
            return new JsonResponse(['error' => 'Access denied'], 403);
        }

        return new JsonResponse(['success' => true]);
    }

    /**
     * @throws Exception
     */
    private function reject(string $table, int $uid, int|false|null $status, int|false|null $assignee): ?JsonResponse
    {
        if ('' === $table || $uid <= 0 || null === $status || null === $assignee || (false === $status && false === $assignee) || !ExtensionUtility::isRegisteredRecordTable($table)) {
            return new JsonResponse(['error' => 'Missing or invalid parameters'], 400);
        }

        if (is_int($status) && $status > 0 && null === $this->statusRepository->findByUid($status)) {
            return new JsonResponse(['error' => 'Unknown status'], 400);
        }

        $record = $this->recordRepository->findByUid($table, $uid, true);
        if (!is_array($record)) {
            return new JsonResponse(['error' => 'Record not found'], 404);
        }

        if (!PermissionUtility::checkContentStatusVisibility() || !PermissionUtility::checkAccessForRecord($table, $record)) {
            return new JsonResponse(['error' => 'Access denied'], 403);
        }

        return null;
    }

    /**
     * The value as int, false when the key is missing and null when it is not a non-negative integer.
     *
     * @param array<mixed> $body
     */
    private function intOrFalse(array $body, string $key): int|false|null
    {
        if (!array_key_exists($key, $body)) {
            return false;
        }

        return is_scalar($body[$key]) && 1 === preg_match('/^\d+$/', (string) $body[$key]) ? (int) $body[$key] : null;
    }
}

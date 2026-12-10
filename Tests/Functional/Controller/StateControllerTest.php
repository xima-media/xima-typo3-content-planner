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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Controller;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Controller\StateController;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * StateControllerTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class StateControllerTest extends AbstractFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importSharedDataSet('status.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages_status_less.csv');
    }

    #[Test]
    public function changesTheStatus(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();

        $response = $this->get(StateController::class)->changeAction($this->createRequest(['table' => 'pages', 'uid' => 20, 'status' => 1]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->legacyStatus(20));
    }

    #[Test]
    public function rejectsMissingParameters(): void
    {
        $this->loginBackendUser(1);

        self::assertSame(400, $this->get(StateController::class)->changeAction($this->createRequest(['table' => 'pages', 'uid' => 1]))->getStatusCode());
        self::assertSame(400, $this->get(StateController::class)->changeAction($this->createRequest(['table' => 'be_users', 'uid' => 20, 'status' => 1]))->getStatusCode());
    }

    #[Test]
    public function rejectsNegativeAndNonNumericValues(): void
    {
        $this->loginBackendUser(1);
        $controller = $this->get(StateController::class);

        self::assertSame(400, $controller->changeAction($this->createRequest(['table' => 'pages', 'uid' => 20, 'status' => -1]))->getStatusCode());
        self::assertSame(400, $controller->changeAction($this->createRequest(['table' => 'pages', 'uid' => 20, 'status' => 'abc']))->getStatusCode());
        self::assertSame(400, $controller->changeAction($this->createRequest(['table' => 'pages', 'uid' => 20, 'assignee' => [1]]))->getStatusCode());
        self::assertSame(0, $this->legacyStatus(20));
    }

    #[Test]
    public function rejectsAStatusThatDoesNotExist(): void
    {
        $this->loginBackendUser(1);

        self::assertSame(400, $this->get(StateController::class)->changeAction($this->createRequest(['table' => 'pages', 'uid' => 20, 'status' => 9999]))->getStatusCode());
    }

    #[Test]
    public function answersNotFoundForAnUnknownRecord(): void
    {
        $this->loginBackendUser(1);

        self::assertSame(404, $this->get(StateController::class)->changeAction($this->createRequest(['table' => 'pages', 'uid' => 999, 'status' => 1]))->getStatusCode());
    }

    #[Test]
    public function deniesUserWithoutContentPlannerAccess(): void
    {
        $this->loginBackendUser(2);

        $response = $this->get(StateController::class)->changeAction($this->createRequest(['table' => 'pages', 'uid' => 20, 'status' => 1]));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(0, $this->legacyStatus(20));
    }

    private function legacyStatus(int $uid): int
    {
        return (int) $this->get(ConnectionPool::class)->getConnectionForTable('pages')
            ->select([Configuration::FIELD_STATUS], 'pages', ['uid' => $uid])->fetchOne();
    }

    /**
     * @param array<string, mixed> $body
     */
    private function createRequest(array $body): ServerRequestInterface
    {
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn($body);

        return $request;
    }
}

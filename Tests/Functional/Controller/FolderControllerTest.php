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

use PHPUnit\Framework\Attributes\{DataProvider, Test};
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Controller\FolderController;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{BackendUserRepository, FolderStatusRepository};
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * FolderControllerTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class FolderControllerTest extends AbstractFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['enableFilelistSupport'] = 1;
        $this->loginBackendUser();
        $this->createLocalStorage();
    }

    #[Test]
    public function updateStatusActionIgnoresExternalRedirect(): void
    {
        $response = $this->createController()->updateStatusAction(
            $this->createRequest(['identifier' => '1:/user_upload/', 'status' => '3', 'redirect' => 'https://evil.example/']),
        );

        self::assertNotInstanceOf(RedirectResponse::class, $response);
        self::assertSame(200, $response->getStatusCode());
    }

    #[Test]
    public function updateStatusActionRejectsUnknownStorage(): void
    {
        $response = $this->createController()->updateStatusAction(
            $this->createRequest(['identifier' => '99:/user_upload/', 'status' => '3']),
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(0, $this->countFolderStatusRows());
    }

    #[Test]
    public function updateStatusActionRejectsUnknownFolder(): void
    {
        $response = $this->createController()->updateStatusAction(
            $this->createRequest(['identifier' => '1:/does_not_exist/', 'status' => '3']),
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame(0, $this->countFolderStatusRows());
    }

    #[Test]
    public function updateStatusActionRejectsFolderWithoutReadAccess(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/be_users_without_file_access.csv');
        $this->setUpBackendUser(6);
        $this->setUpBackendRequest();

        $response = $this->createController()->updateStatusAction(
            $this->createRequest(['identifier' => '1:/user_upload/', 'status' => '3']),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(0, $this->countFolderStatusRows());
    }

    #[Test]
    public function updateStatusActionRejectsNonExistingAssignee(): void
    {
        $response = $this->createController()->updateStatusAction(
            $this->createRequest(['identifier' => '1:/user_upload/', 'status' => '3'], ['assignee' => '999']),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, $this->countFolderStatusRows());
    }

    #[Test]
    public function updateStatusActionRejectsNonAssignableAssignee(): void
    {
        // Editor User (uid 2) exists but belongs to no group with a content planner permission.
        $response = $this->createController()->updateStatusAction(
            $this->createRequest(['identifier' => '1:/user_upload/', 'status' => '3'], ['assignee' => '2']),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(0, $this->countFolderStatusRows());
    }

    #[Test]
    public function updateStatusActionAcceptsAssignableAssignee(): void
    {
        $response = $this->createController()->updateStatusAction(
            $this->createRequest(['identifier' => '1:/user_upload/', 'status' => '3'], ['assignee' => '1']),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(1, $this->countFolderStatusRows());
    }

    #[Test]
    #[DataProvider('nonCanonicalIdentifierProvider')]
    public function updateStatusActionStoresCanonicalFolderIdentifier(string $identifier): void
    {
        if (!is_dir($this->instancePath.'/fileadmin/user_upload/sub')) {
            mkdir($this->instancePath.'/fileadmin/user_upload/sub', 0o777, true);
        }

        $response = $this->createController()->updateStatusAction(
            $this->createRequest(['identifier' => $identifier, 'status' => '3']),
        );

        self::assertSame(200, $response->getStatusCode());
        $row = $this->get(FolderStatusRepository::class)->findByCombinedIdentifier('1:/user_upload/sub/');
        self::assertIsArray($row);
        self::assertSame(1, $this->countFolderStatusRows());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonCanonicalIdentifierProvider(): array
    {
        return [
            'without trailing slash' => ['1:/user_upload/sub'],
            'with parent segment' => ['1:/user_upload/other/../sub/'],
        ];
    }

    #[Test]
    public function updateStatusActionRejectsNonStringIdentifier(): void
    {
        $response = $this->createController()->updateStatusAction(
            $this->createRequest(['identifier' => ['1:/user_upload/'], 'status' => '3']),
        );

        self::assertSame(400, $response->getStatusCode());
    }

    private function createController(): FolderController
    {
        return new FolderController(
            $this->get(FolderStatusRepository::class),
            $this->get(ResourceFactory::class),
            $this->get(BackendUserRepository::class),
        );
    }

    private function countFolderStatusRows(): int
    {
        return $this->getConnectionPool()
            ->getConnectionForTable(Configuration::TABLE_FOLDER)
            ->count('*', Configuration::TABLE_FOLDER, []);
    }

    private function createLocalStorage(): void
    {
        $configuration = "<?xml version='1.0' encoding='UTF-8' standalone='yes' ?>"
            .'<T3FlexForms><data><sheet index=\'sDEF\'><language index=\'lDEF\'>'
            .'<field index=\'basePath\'><value index=\'vDEF\'>fileadmin/</value></field>'
            .'<field index=\'pathType\'><value index=\'vDEF\'>relative</value></field>'
            .'<field index=\'caseSensitive\'><value index=\'vDEF\'>1</value></field>'
            .'</language></sheet></data></T3FlexForms>';

        $this->getConnectionPool()->getConnectionForTable('sys_file_storage')->insert('sys_file_storage', [
            'uid' => 1,
            'pid' => 0,
            'name' => 'fileadmin/ (test)',
            'driver' => 'Local',
            'configuration' => $configuration,
            'is_default' => 1,
            'is_browsable' => 1,
            'is_public' => 1,
            'is_writable' => 1,
            'is_online' => 1,
        ]);

        if (!is_dir($this->instancePath.'/fileadmin/user_upload')) {
            mkdir($this->instancePath.'/fileadmin/user_upload', 0o777, true);
        }
    }

    /**
     * @param array<string, mixed> $queryParams
     * @param array<string, mixed> $body
     */
    private function createRequest(array $queryParams, array $body = []): ServerRequestInterface
    {
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn($body);
        $request->method('getQueryParams')->willReturn($queryParams);

        return $request;
    }
}

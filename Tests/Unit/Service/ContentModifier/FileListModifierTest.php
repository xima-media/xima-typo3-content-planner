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

namespace Xima\XimaTypo3ContentPlanner\Tests\Unit\Service\ContentModifier;

use PHPUnit\Framework\Attributes\{RunInSeparateProcess, Test};
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Core\RequestId;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Page\PageRenderer;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{FolderStatusRepository, RecordRepository, StatusRepository, SysFileMetadataRepository};
use Xima\XimaTypo3ContentPlanner\Service\ContentModifier\FileListModifier;
use Xima\XimaTypo3ContentPlanner\Service\FileList\FileListStatusService;
use Xima\XimaTypo3ContentPlanner\Service\Header\InfoGenerator;
use Xima\XimaTypo3ContentPlanner\Service\SelectionBuilder\ListSelectionService;

/**
 * FileListModifierTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class FileListModifierTest extends AbstractModifierTestCase
{
    private const CSS_WITH_BACKREFERENCES = 'tr[data-filelist-identifier="1:/$1/\1/"] > td { background-color: red; }';
    private const CONTAINER = '<div class="t3-filelist-container">';
    // The tile view takes no stylesheet link, which needs a bootstrapped TYPO3 to resolve
    private const TILES = '<div class="resource-tiles"></div>';
    private const ORIGINAL_BODY = '<html><body>'.self::CONTAINER.self::TILES.'</div></body></html>';

    protected function setUp(): void
    {
        // The folder header is only injected in the banner display mode
        $extensionConfiguration = $this->createMock(ExtensionConfiguration::class);
        $extensionConfiguration->method('get')
            ->with(Configuration::EXT_KEY)
            ->willReturn([Configuration::FEATURE_HEADER_DISPLAY_MODE => Configuration::HEADER_DISPLAY_MODE_BANNER]);
        GeneralUtility::addInstance(ExtensionConfiguration::class, $extensionConfiguration);
    }

    protected function tearDown(): void
    {
        GeneralUtility::purgeInstances();
    }

    #[Test]
    public function modifyInjectsHeaderAndStylesContainingBackreferencesLiterally(): void
    {
        $response = $this->buildSubject()->modify($this->buildRequest(), $this->buildHandler(self::ORIGINAL_BODY));

        self::assertSame(
            '<html><body>'.self::CONTAINER.self::HEADER_WITH_BACKREFERENCES
                .'<style>'.self::CSS_WITH_BACKREFERENCES.'</style>'.self::TILES.'</div></body></html>',
            (string) $response->getBody(),
        );
    }

    #[Test]
    #[RunInSeparateProcess]
    public function modifyReturnsUnmodifiedBodyWhenReplacementFails(): void
    {
        $this->forcePcreFailure();

        $response = $this->buildSubject()->modify($this->buildRequest(), $this->buildHandler(self::ORIGINAL_BODY));

        self::assertSame(self::ORIGINAL_BODY, (string) $response->getBody());
    }

    private function buildSubject(): FileListModifier
    {
        $infoGenerator = self::createStub(InfoGenerator::class);
        $infoGenerator->method('generateFolderStatusHeader')->willReturn(self::HEADER_WITH_BACKREFERENCES);
        $fileListStatusService = self::createStub(FileListStatusService::class);
        $fileListStatusService->method('generateStatusStyles')->willReturn(self::CSS_WITH_BACKREFERENCES);

        return new FileListModifier(
            self::createStub(StatusRepository::class),
            self::createStub(RecordRepository::class),
            $fileListStatusService,
            self::createStub(ListSelectionService::class),
            self::createStub(SysFileMetadataRepository::class),
            self::createStub(FolderStatusRepository::class),
            self::createStub(IconFactory::class),
            $infoGenerator,
            self::createStub(PageRenderer::class),
            new RequestId(),
        );
    }

    private function buildRequest(): ServerRequest
    {
        return (new ServerRequest('https://example.com/typo3/index.php', 'GET'))
            ->withQueryParams(['id' => '1:/user_upload/']);
    }
}

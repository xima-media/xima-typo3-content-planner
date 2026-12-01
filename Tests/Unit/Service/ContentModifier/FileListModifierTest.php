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
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Page\PageRenderer;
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
    private const TABLE = '<table id="typo3-filelist"></table>';
    private const ORIGINAL_BODY = '<html><body>'.self::CONTAINER.self::TABLE.'</div></body></html>';

    #[Test]
    public function modifyInjectsHeaderAndStylesContainingBackreferencesLiterally(): void
    {
        $response = $this->buildSubject()->modify($this->buildRequest(), $this->buildHandler(self::ORIGINAL_BODY));

        self::assertSame(
            '<html><body>'.self::CONTAINER.self::HEADER_WITH_BACKREFERENCES
                .'<style>'.self::CSS_WITH_BACKREFERENCES.'</style>'.self::TABLE.'</div></body></html>',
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
        );
    }

    private function buildRequest(): ServerRequest
    {
        return (new ServerRequest('https://example.com/typo3/index.php', 'GET'))
            ->withQueryParams(['id' => '1:/user_upload/']);
    }
}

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
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{RecordRepository, StatusRepository};
use Xima\XimaTypo3ContentPlanner\Service\ContentModifier\WebListModifier;
use Xima\XimaTypo3ContentPlanner\Service\Header\InfoGenerator;

/**
 * WebListModifierTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class WebListModifierTest extends AbstractModifierTestCase
{
    private const PAGE_TITLE = '<typo3-backend-editable-page-title>Home</typo3-backend-editable-page-title>';
    private const ORIGINAL_BODY = '<html><body>'.self::PAGE_TITLE.'</body></html>';

    #[Test]
    public function modifyInjectsHeaderContainingBackreferencesLiterally(): void
    {
        $response = $this->buildSubject()->modify($this->buildRequest(), $this->buildHandler(self::ORIGINAL_BODY));

        self::assertSame(
            '<html><body>'.self::PAGE_TITLE.self::HEADER_WITH_BACKREFERENCES.'</body></html>',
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

    private function buildSubject(): WebListModifier
    {
        $infoGenerator = self::createStub(InfoGenerator::class);
        $infoGenerator->method('generateStatusHeader')->willReturn(self::HEADER_WITH_BACKREFERENCES);

        return new WebListModifier(
            self::createStub(StatusRepository::class),
            self::createStub(RecordRepository::class),
            $infoGenerator,
        );
    }

    private function buildRequest(): ServerRequest
    {
        return (new ServerRequest('https://example.com/typo3/index.php', 'GET'))
            ->withQueryParams(['id' => '1']);
    }
}

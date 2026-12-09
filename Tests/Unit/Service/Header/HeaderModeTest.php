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

namespace Xima\XimaTypo3ContentPlanner\Tests\Unit\Service\Header;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Xima\XimaTypo3ContentPlanner\Service\Header\HeaderMode;

/**
 * HeaderModeTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class HeaderModeTest extends TestCase
{
    #[Test]
    public function onlyTheContentElementModeRendersTheStrip(): void
    {
        self::assertSame('Backend/Header/StatusStrip', HeaderMode::CONTENT_ELEMENT->template());

        foreach ([HeaderMode::EDIT, HeaderMode::WEB_LAYOUT, HeaderMode::WEB_LIST, HeaderMode::FILE_LIST] as $mode) {
            self::assertSame('Backend/Header/HeaderInfo', $mode->template(), $mode->value);
        }
    }

    #[Test]
    public function tryFromReturnsNullForUnknownValue(): void
    {
        self::assertNull(HeaderMode::tryFrom('unknown'));
    }
}

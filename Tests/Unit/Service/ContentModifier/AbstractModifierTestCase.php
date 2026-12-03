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

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Http\Response;

/**
 * AbstractModifierTestCase.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
abstract class AbstractModifierTestCase extends TestCase
{
    protected const HEADER_WITH_BACKREFERENCES = '<div class="cp-header">Ticket for $10, $1 and \1</div>';

    /**
     * Without JIT, a backtrack limit of 1 makes the modifier patterns fail with PREG_BACKTRACK_LIMIT_ERROR.
     * PHP caches compiled patterns per process and the ini changes are not restored, so callers must run in a separate process.
     */
    final protected function forcePcreFailure(): void
    {
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
    }

    final protected function buildHandler(string $body): RequestHandlerInterface
    {
        return new class($body) implements RequestHandlerInterface {
            public function __construct(private readonly string $body) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $response = new Response('php://temp');
                $response->getBody()->write($this->body);

                return $response;
            }
        };
    }
}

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

namespace Xima\XimaTypo3ContentPlanner\Service\ContentModifier;

use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Core\Http\Stream;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{RecordRepository, StatusRepository};

/**
 * AbstractModifier.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
abstract class AbstractModifier
{
    public function __construct(
        protected readonly StatusRepository $statusRepository,
        protected readonly RecordRepository $recordRepository,
    ) {}

    /**
     * Swaps in the modified body while keeping the inner response's status code,
     * reason phrase and headers (e.g. CSP nonces, cache directives) intact.
     */
    final protected function replaceBody(ResponseInterface $response, string $content): ResponseInterface
    {
        $body = new Stream('php://temp', 'r+');
        $body->write($content);
        $body->rewind();

        return $response->withBody($body);
    }

    /**
     * A callback instead of a replacement string, so "$1" or "\1" in injected editor text stays literal.
     * On a PCRE error the content is returned unchanged instead of null.
     */
    final protected function insertAroundMatches(string $pattern, string $content, string $before, string $after = ''): string
    {
        return preg_replace_callback(
            $pattern,
            static fn (array $match): string => $before.$match[0].$after,
            $content,
        ) ?? $content;
    }
}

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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Widgets;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Page\JavaScriptModuleInstruction;
use TYPO3\CMS\Dashboard\Widgets\WidgetConfigurationInterface;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;
use Xima\XimaTypo3ContentPlanner\Widgets\ContentCommentWidget;
use Xima\XimaTypo3ContentPlanner\Widgets\Provider\ContentCommentDataProvider;

/**
 * ContentCommentWidgetTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class ContentCommentWidgetTest extends AbstractFunctionalTestCase
{
    private WidgetConfigurationInterface $configuration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importSharedDataSet('status.csv');
        $this->loginBackendUser();
        $this->setUpBackendRequest('dashboard', ['id' => 1]);

        $this->configuration = $this->createMock(WidgetConfigurationInterface::class);
    }

    #[Test]
    public function renderWidgetContentRendersOpenUndeletedComments(): void
    {
        $this->importCSVDataSet(__DIR__.'/Provider/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Provider/Fixtures/comments.csv');

        $content = $this->createWidget()->renderWidgetContent();

        self::assertStringContainsString('content-planner-comment', $content);
        self::assertStringContainsString('Open comment', $content);
        self::assertStringNotContainsString('Resolved comment', $content);
        self::assertStringNotContainsString('Deleted comment', $content);
        self::assertStringNotContainsString('content-planner-widget__empty-icon', $content);
    }

    #[Test]
    public function renderWidgetContentRendersNoRecordDataWhenContentPlannerIsHiddenForTheUser(): void
    {
        $this->importCSVDataSet(__DIR__.'/Provider/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Provider/Fixtures/comments.csv');
        $this->currentBackendUser()->user['tx_ximatypo3contentplanner_hide'] = 1;

        $content = $this->createWidget()->renderWidgetContent();

        self::assertStringNotContainsString('Open comment', $content);
        self::assertStringContainsString('callout', $content);
    }

    #[Test]
    public function renderWidgetContentRendersEmptyStateWhenNoComments(): void
    {
        $content = $this->createWidget()->renderWidgetContent();

        self::assertStringContainsString('content-planner-widget__empty-icon', $content);
        self::assertStringNotContainsString('content-planner-comment__header', $content);
    }

    #[Test]
    public function renderWidgetContentRendersReplyBadgeForReplyComments(): void
    {
        $this->importCSVDataSet(__DIR__.'/Provider/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments_reply.csv');

        $content = $this->createWidget()->renderWidgetContent();

        self::assertStringContainsString('Root comment', $content);
        self::assertStringContainsString('Reply comment', $content);
        self::assertStringContainsString('Reply', $content);
    }

    #[Test]
    public function renderWidgetContentResolvesMentionsInsteadOfRawMarkup(): void
    {
        $this->importCSVDataSet(__DIR__.'/Provider/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments_mention.csv');

        $content = $this->createWidget()->renderWidgetContent();

        // CP-35 (#407): the raw persisted marker (an unresolved <a>, no display name) must never
        // reach the widget output ...
        self::assertStringNotContainsString('stale-name', $content);
        self::assertDoesNotMatchRegularExpression('/<a class="ctp-mention"/', $content);
        // ... it must be resolved to the current display name, as in the record modal, but the
        // teaser is plain text: no <button> and no markup of any kind.
        self::assertStringNotContainsString('<button', $content);
        self::assertStringContainsString('@Administrator (admin)', $content);
    }

    #[Test]
    public function renderWidgetContentDoesNotNestTheCommentTextInsideAnAnchor(): void
    {
        $this->importCSVDataSet(__DIR__.'/Provider/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments_mention.csv');

        $content = $this->createWidget()->renderWidgetContent();

        // The comment text is a <div>, not a link: the record link in the header is the one anchor
        // of the entry. See Widgets.css.
        self::assertMatchesRegularExpression(
            '/<div class="content-planner-comment__text content-planner-comment__text--widget">/',
            $content,
        );
        self::assertDoesNotMatchRegularExpression(
            '/<a[^>]*class="content-planner-comment__text/',
            $content,
        );
    }

    #[Test]
    public function renderWidgetContentRendersCommentTextAsPlainTeaser(): void
    {
        $this->importCSVDataSet(__DIR__.'/Provider/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments_html.csv');

        $content = $this->createWidget()->renderWidgetContent();

        self::assertStringContainsString('Intro text Nested link', $content);
        self::assertStringNotContainsString('<table', $content);
        self::assertStringNotContainsString('example.com', $content);
        self::assertStringNotContainsString('<script', $content);
        self::assertStringNotContainsString('&amp;nbsp;', $content);
        self::assertStringContainsString('&lt;b&gt;escaped&lt;/b&gt;', $content);
        self::assertStringNotContainsString('<b>', $content);
        self::assertStringNotContainsString(str_repeat('a', 160), $content);
        self::assertStringContainsString('…', $content);
    }

    #[Test]
    public function getJavaScriptModuleInstructionsLoadTheMentionCardModule(): void
    {
        $modules = array_map(
            static fn (JavaScriptModuleInstruction $instruction): string => $instruction->getName(),
            $this->createWidget()->getJavaScriptModuleInstructions(),
        );

        // Without it the resolved @mentions render as plain buttons without the profile card.
        self::assertContains('@content-planner/comment-mention-card.js', $modules);
    }

    private function createWidget(): ContentCommentWidget
    {
        return new ContentCommentWidget(
            $this->configuration,
            new ContentCommentDataProvider($this->get(ConnectionPool::class)),
        );
    }
}

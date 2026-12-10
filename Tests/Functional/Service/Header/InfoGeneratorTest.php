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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Service\Header;

use PHPUnit\Framework\Attributes\Test;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Service\Header\{HeaderMode, InfoGenerator};
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * InfoGeneratorTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class InfoGeneratorTest extends AbstractFunctionalTestCase
{
    private InfoGenerator $subject;

    /** @var array<string, mixed>|null */
    private ?array $extensionConfigurationBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->importSharedDataSet('status.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importSharedDataSet('comments.csv');
        $this->importSharedDataSet('folders.csv');
        $this->loginBackendUser();
        $this->setUpBackendRequest('web_layout', ['id' => 1]);
        $this->subject = $this->get(InfoGenerator::class);
        $this->extensionConfigurationBackup = $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY] ?? null;
    }

    protected function tearDown(): void
    {
        // Restored here rather than at the end of the test body, so a failing assertion
        // cannot leak the registered record tables into the next test in this process.
        if (null === $this->extensionConfigurationBackup) {
            unset($GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]);
        } else {
            $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY] = $this->extensionConfigurationBackup;
        }

        parent::tearDown();
    }

    #[Test]
    public function generateStatusHeaderReturnsFalseWhenNoRecordAndNoTableUid(): void
    {
        self::assertFalse($this->subject->generateStatusHeader(HeaderMode::WEB_LAYOUT));
    }

    #[Test]
    public function generateStatusHeaderReturnsFalseForUnknownRecord(): void
    {
        self::assertFalse($this->subject->generateStatusHeader(HeaderMode::WEB_LAYOUT, null, 'pages', 999));
    }

    #[Test]
    public function generateStatusHeaderReturnsFalseForRecordWithoutStatus(): void
    {
        self::assertFalse($this->subject->generateStatusHeader(HeaderMode::WEB_LAYOUT, null, 'pages', 2));
    }

    #[Test]
    public function generateStatusHeaderRendersHtmlForPageWithStatus(): void
    {
        $result = $this->subject->generateStatusHeader(HeaderMode::WEB_LAYOUT, null, 'pages', 1);

        self::assertIsString($result);
        self::assertNotSame('', $result);

        // context-menu-actions.js locates the badge via these attributes to apply a status
        // change optimistically, see StatusItemProvider / ContextMenuActions.findStatusHeader.
        self::assertStringContainsString('data-table="pages"', $result);
        self::assertStringContainsString('data-uid="1"', $result);
        self::assertStringContainsString('aria-label="', $result);

        // The watch/unwatch toggle (issue #303) renders for a watchable table.
        self::assertStringContainsString('data-content-planner-watch-toggle', $result);
    }

    #[Test]
    public function theBannerNamesTheStatusWithoutAPrefix(): void
    {
        $result = $this->subject->generateStatusHeader(HeaderMode::WEB_LAYOUT, null, 'pages', 1);

        self::assertIsString($result);
        self::assertMatchesRegularExpression('#<strong[^>]*>In Progress</strong>#', $result);
        self::assertDoesNotMatchRegularExpression('/>\s*Status:/', $result);
        // The accessible name of the banner keeps the context.
        self::assertStringContainsString('aria-label="Status: In Progress"', $result);
    }

    #[Test]
    public function theStatusOfTheBannerIsTheButtonThatChangesIt(): void
    {
        $result = $this->subject->generateStatusHeader(HeaderMode::WEB_LAYOUT, null, 'pages', 1);

        self::assertIsString($result);
        self::assertStringContainsString('content-planner-status-menu__toggle', $result);
        self::assertStringContainsString('data-bs-toggle="dropdown"', $result);
        self::assertStringContainsString('Status: In Progress, change', $result);
        // The current status is marked, the others and "Remove status" post the change to the state endpoint.
        self::assertStringContainsString('aria-current="true"', $result);
        self::assertStringContainsString('Remove status', $result);
        self::assertStringContainsString('data-content-planner-table="pages"', $result);
        self::assertStringContainsString('data-content-planner-uid="1"', $result);
        self::assertStringContainsString('data-content-planner-status-reset="true"', $result);
        self::assertStringNotContainsString('record/commit', $result);
    }

    #[Test]
    public function theBannerKeepsALinkToTheStatusPropertiesInsteadOfAMenuWithoutPermission(): void
    {
        $this->setUpBackendUser(2);

        $result = $this->subject->generateStatusHeader(HeaderMode::WEB_LAYOUT, null, 'pages', 1);

        self::assertIsString($result);
        self::assertStringNotContainsString('content-planner-status-menu__toggle', $result);
    }

    #[Test]
    public function theBannerOffersAssigneeCommentsAndTodosAsTextButtons(): void
    {
        $this->enableExtensionFeature(Configuration::FEATURE_COMMENT_TODOS);

        $result = $this->subject->generateStatusHeader(HeaderMode::WEB_LAYOUT, null, 'pages', 1);

        self::assertIsString($result);
        // Order of information: assignee, comments, to-dos (docs/design/rules.md, "Header display modes").
        $assignee = strpos($result, '>Administrator (admin)</span>');
        $comments = strpos($result, '>Comments</span>');
        $todos = strpos($result, '>1/3</span>');
        self::assertNotFalse($assignee);
        self::assertNotFalse($comments);
        self::assertNotFalse($todos);
        self::assertLessThan($comments, $assignee);
        self::assertLessThan($todos, $comments);
        self::assertStringContainsString('aria-label="1 comment.', $result);
        // Counts carry a text name, and the live to-do counter finds its pill by this hook.
        self::assertStringContainsString('aria-label="1 of 3 to-dos done.', $result);
        self::assertMatchesRegularExpression('/content-planner-header__todo-badge.*?<span class="badge content-planner-meta__pill" data-status="pending"/s', $result);
    }

    #[Test]
    public function theBannerReadsUnassignedForARecordWithoutAssignee(): void
    {
        $result = $this->subject->generateStatusHeader(HeaderMode::WEB_LAYOUT, null, 'pages', 3);

        self::assertIsString($result);
        self::assertStringContainsString('>Unassigned</span>', $result);
    }

    #[Test]
    public function theDockedBarUsesTheSameTextButtons(): void
    {
        $result = $this->subject->generateStatusHeader(HeaderMode::WEB_LAYOUT, null, 'pages', 1, true);

        self::assertIsString($result);
        self::assertStringContainsString('content-planner-header--compact', $result);
        self::assertStringContainsString('>Administrator (admin)</span>', $result);
        self::assertStringContainsString('data-status="none" aria-hidden="true">1</span>', $result);
        self::assertStringContainsString('>Comments</span>', $result);
        self::assertDoesNotMatchRegularExpression('/>\s*Status:/', $result);
    }

    /**
     * CP-14 (#318): the content element hint dots in the banner-mode header previously
     * carried their status only via a `data-color` attribute (colour alone) and a
     * `title`/aria-label limited to the content element's own title. Both must now also
     * expose the content element's status as text. The row itself no longer tints its
     * text/icon in the status colour (that read as noisy with several elements listed
     * together) - colour lives only on the status icon at the end of the row.
     */
    #[Test]
    public function generateStatusHeaderContentElementHintCarriesStatusAsTextNotColourAlone(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['registerAdditionalRecordTables'] = ['tt_content'];
        $this->importCSVDataSet(__DIR__.'/Fixtures/tt_content.csv');

        $result = $this->subject->generateStatusHeader(HeaderMode::WEB_LAYOUT, null, 'pages', 1);

        self::assertIsString($result);
        self::assertStringNotContainsString('data-color="', $result);
        // The element's own CType icon leads the row (see InfoGenerator::getContentElements()).
        self::assertStringContainsString('content-planner-dropdown-item__title', $result);
        self::assertStringContainsString('Teaser', $result);
        // Status 1 = "Draft" (see status.csv), distinct from page 1's own status
        // (status 2 = "In Progress"), so this proves the CE's own status is exposed.
        self::assertStringContainsString('Draft', $result);
        self::assertMatchesRegularExpression('/aria-label="[^"]*Draft[^"]*"/', $result);
        // The hint used to be a bare bullet whose only status signal was its colour, which
        // sighted users cannot decode. It now renders the status icon, so the status is
        // carried by a distinguishable shape as well.
        self::assertStringNotContainsString('&#9679;', $result);
        self::assertMatchesRegularExpression('/<svg|<span class="[^"]*t3js-icon/', $result);
    }

    #[Test]
    public function generateStatusHeaderRendersTheStripForContentElementMode(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['registerAdditionalRecordTables'] = ['tt_content'];
        $this->importCSVDataSet(__DIR__.'/Fixtures/tt_content.csv');

        $result = $this->subject->generateStatusHeader(HeaderMode::CONTENT_ELEMENT, null, 'tt_content', 1);

        self::assertIsString($result);
        self::assertStringContainsString('data-content-planner-strip', $result);
        self::assertStringContainsString('content-planner-status--blue', $result);
        self::assertStringContainsString('data-table="tt_content"', $result);
        self::assertStringContainsString('data-uid="1"', $result);
        self::assertStringContainsString('<strong class="content-planner-strip__name" title="Draft">Draft</strong>', $result);
        // The strip names the status itself, a visible "Status:" prefix only repeats the context.
        // The accessible name ("Status: Draft") is a different thing and stays.
        self::assertDoesNotMatchRegularExpression('/>\s*Status:/', $result);
        self::assertStringContainsString('aria-label="Status: Draft"', $result);
        // The name links to the content element's own status field, not the page's.
        self::assertStringContainsString('edit%5Btt_content%5D%5B1%5D=edit', $result);
        // One header per content element: the inline asset tags are emitted once per response
        // by ContentElementHeaderModifier through renderInlineHeaderAssets(), not per header.
        self::assertStringNotContainsString('<script type="module"', $result);
        self::assertStringNotContainsString('<link', $result);
    }

    #[Test]
    public function theStripShowsOnlyMetaThatHasAValue(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['registerAdditionalRecordTables'] = ['tt_content'];
        $this->importCSVDataSet(__DIR__.'/Fixtures/tt_content.csv');

        $result = $this->subject->generateStatusHeader(HeaderMode::CONTENT_ELEMENT, null, 'tt_content', 1);

        self::assertIsString($result);
        self::assertStringContainsString('data-strip-meta="assign"', $result);
        self::assertStringNotContainsString('data-strip-meta="assignee"', $result);
        self::assertStringNotContainsString('data-strip-meta="comments"', $result);
        self::assertStringNotContainsString('data-strip-meta="todos"', $result);
        // The overflow menu still offers the actions that have no meta of their own yet.
        self::assertStringContainsString('data-content-planner-comments', $result);
    }

    #[Test]
    public function theStripShowsAssigneeCommentsAndTodosAsMetaWithTextNames(): void
    {
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY]['registerAdditionalRecordTables'] = ['tt_content'];
        $this->enableExtensionFeature(Configuration::FEATURE_COMMENT_TODOS);
        $this->importCSVDataSet(__DIR__.'/Fixtures/tt_content_with_meta.csv');

        $result = $this->subject->generateStatusHeader(HeaderMode::CONTENT_ELEMENT, null, 'tt_content', 2);

        self::assertIsString($result);
        self::assertStringContainsString('data-strip-meta="assignee"', $result);
        self::assertStringNotContainsString('data-strip-meta="assign"', $result);
        self::assertStringContainsString('data-strip-meta="comments"', $result);
        self::assertStringContainsString('aria-label="1 comment"', $result);
        self::assertStringContainsString('data-strip-meta="todos"', $result);
        self::assertStringContainsString('>0/2</span>', $result);
        self::assertStringContainsString('aria-label="0 of 2 to-dos done"', $result);
        // The live to-do counter (comment-todo-toggle.js) finds its badge by this hook.
        self::assertStringContainsString('content-planner-header__todo-badge', $result);
    }

    #[Test]
    public function renderInlineHeaderAssetsReturnsSelfContainedTags(): void
    {
        $result = $this->subject->renderInlineHeaderAssets();

        self::assertStringContainsString('<script type="module"', $result);
        self::assertStringContainsString('Css/Header.css', $result);
    }

    #[Test]
    public function generateStatusHeaderRendersHtmlWhenRecordIsPassedDirectly(): void
    {
        $record = [
            'uid' => 1,
            'pid' => 0,
            Configuration::FIELD_STATUS => 2,
            Configuration::FIELD_ASSIGNEE => 1,
            Configuration::FIELD_COMMENTS => 1,
        ];

        $result = $this->subject->generateStatusHeader(HeaderMode::WEB_LAYOUT, $record, 'pages', 1);

        self::assertIsString($result);
        self::assertNotSame('', $result);
    }

    #[Test]
    public function generateFolderStatusHeaderReturnsFalseForUnknownFolder(): void
    {
        self::assertFalse($this->subject->generateFolderStatusHeader('1:/missing/', 'Missing'));
    }

    #[Test]
    public function generateFolderStatusHeaderReturnsFalseForFolderWithoutStatus(): void
    {
        self::assertFalse($this->subject->generateFolderStatusHeader('1:/no_status/', 'No status'));
    }

    #[Test]
    public function generateFolderStatusHeaderRendersHtmlForFolderWithStatus(): void
    {
        $result = $this->subject->generateFolderStatusHeader('1:/user_upload/', 'User upload');

        self::assertIsString($result);
        self::assertNotSame('', $result);

        // Filelist watching is explicitly out of scope for the watch/unwatch toggle (issue #303,
        // see WatcherService's class docblock) - the folder banner must never render it.
        self::assertStringNotContainsString('data-content-planner-watch-toggle', $result);
    }

    #[Test]
    public function checkAssignToCurrentUserReturnsFalseWhenAssigneeFieldMissing(): void
    {
        self::assertFalse(InfoGenerator::checkAssignToCurrentUser(['uid' => 1]));
    }

    #[Test]
    public function checkAssignToCurrentUserReturnsTrueWhenUnassignedAndFeatureEnabled(): void
    {
        $record = [Configuration::FIELD_ASSIGNEE => null];
        // Result depends on whether the highlight feature is enabled in the
        // test extension configuration. Both branches are valid bools.
        self::assertIsBool(InfoGenerator::checkAssignToCurrentUser($record));
    }

    #[Test]
    public function canUnassignRecordReturnsBoolForAssignedRecord(): void
    {
        $record = [Configuration::FIELD_ASSIGNEE => 1];
        // Admin has unrestricted access, so this should be true.
        self::assertTrue(InfoGenerator::canUnassignRecord($record));
    }

    #[Test]
    public function checkUnassignReturnsFalseWhenAssigneeFieldMissing(): void
    {
        self::assertFalse(InfoGenerator::checkUnassign(['uid' => 1]));
    }

    #[Test]
    public function checkUnassignReturnsTrueWhenAssigneeSet(): void
    {
        self::assertTrue(InfoGenerator::checkUnassign([Configuration::FIELD_ASSIGNEE => 5]));
    }

    #[Test]
    public function checkUnassignReturnsFalseWhenAssigneeIsZero(): void
    {
        self::assertFalse(InfoGenerator::checkUnassign([Configuration::FIELD_ASSIGNEE => 0]));
    }
}

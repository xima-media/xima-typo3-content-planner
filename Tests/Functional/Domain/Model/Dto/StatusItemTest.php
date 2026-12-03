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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\Domain\Model\Dto;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Http\{NormalizedParams, ServerRequest};
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\StatusItem;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * StatusItemTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class StatusItemTest extends AbstractFunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->importSharedDataSet('status.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comment.csv');
        $this->loginBackendUser();
        $this->initBackendRequest();
    }

    #[Test]
    public function createResolvesStatusFromRow(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertInstanceOf(StatusItem::class, $item);
        self::assertSame('In Progress', $item->getStatus());
    }

    #[Test]
    public function createWithoutStatusReturnsNullStatus(): void
    {
        $row = $this->pageRow();
        $row['tx_ximatypo3contentplanner_status'] = 0;

        $item = StatusItem::create($row);

        self::assertNull($item->getStatus());
    }

    #[Test]
    public function getTitleReturnsRecordTitle(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertSame('Home', $item->getTitle());
    }

    #[Test]
    public function getStatusIconReturnsRenderedIcon(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertStringContainsString('<', $item->getStatusIcon());
    }

    /**
     * CP-14 (#318): status must never be conveyed by colour alone in the dashboard
     * widgets, so the icon markup must also carry the status title as real text.
     */
    #[Test]
    public function getStatusIconCarriesStatusTitleAsTextForA11y(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertStringContainsString('In Progress', $item->getStatusIcon());
    }

    #[Test]
    public function getRecordIconReturnsRenderedIcon(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertStringContainsString('<', $item->getRecordIcon());
    }

    #[Test]
    public function getRecordLinkReturnsNonEmptyString(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertNotSame('', $item->getRecordLink());
    }

    #[Test]
    public function getAssigneeReturnsAssigneeUid(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertSame(1, $item->getAssignee());
    }

    #[Test]
    public function getAssigneeNameReturnsBackendUsername(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertStringContainsString('admin', $item->getAssigneeName());
    }

    #[Test]
    public function getAssigneeShortNameReturnsJustTheRealNameNotTheUsernameCombo(): void
    {
        $item = StatusItem::create($this->pageRow());

        // be_users.csv: uid 1 has realName "Administrator" - getAssigneeName()'s combined
        // "Administrator (admin)" form is deliberately not what this method returns.
        self::assertSame('Administrator', $item->getAssigneeShortName());
    }

    #[Test]
    public function getAssigneeShortNamePrefersRealNameOverUsernameForAnotherUser(): void
    {
        $row = $this->pageRow();
        $row['tx_ximatypo3contentplanner_assignee'] = 2;

        $item = StatusItem::create($row);

        // be_users.csv: uid 2 ("editor") has realName "Editor User".
        self::assertSame('Editor User', $item->getAssigneeShortName());
    }

    #[Test]
    public function getAssigneeShortNameFallsBackToUsernameWithoutRealName(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/be_users_no_realname.csv');

        $row = $this->pageRow();
        $row['tx_ximatypo3contentplanner_assignee'] = 4;

        $item = StatusItem::create($row);

        self::assertSame('norealname', $item->getAssigneeShortName());
    }

    #[Test]
    public function getRecordTypeLabelReturnsTheTableTitle(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertSame('Page', $item->getRecordTypeLabel());
    }

    #[Test]
    public function getAssigneeAvatarReturnsString(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertIsString($item->getAssigneeAvatar());
    }

    #[Test]
    public function getCommentsHtmlContainsBadgeWhenCommentsPresent(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertStringContainsString('badge', $item->getCommentsHtml());
        self::assertStringContainsString('2', $item->getCommentsHtml());
    }

    #[Test]
    public function getCommentsHtmlIsEmptyWithoutComments(): void
    {
        $row = $this->pageRow();
        $row['tx_ximatypo3contentplanner_comments'] = 0;

        $item = StatusItem::create($row);

        self::assertSame('', $item->getCommentsHtml());
    }

    #[Test]
    public function getAssignedToCurrentUserReturnsBool(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertIsBool($item->getAssignedToCurrentUser());
    }

    #[Test]
    public function getToDoHtmlReturnsString(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertIsString($item->getToDoHtml());
    }

    #[Test]
    public function getToDoTotalCountsComments(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertIsInt($item->getToDoTotal());
    }

    #[Test]
    public function getToDoResolvedReturnsInt(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertIsInt($item->getToDoResolved());
    }

    #[Test]
    public function getToDoShareUrlReturnsString(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertIsString($item->getToDoShareUrl());
    }

    #[Test]
    public function getSiteNameReturnsNullWithoutMultipleSites(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertNull($item->getSiteName());
    }

    #[Test]
    public function getSiteIconReturnsNullWithoutMultipleSites(): void
    {
        $item = StatusItem::create($this->pageRow());

        self::assertNull($item->getSiteIcon());
    }

    #[Test]
    public function getSiteNameReturnsUnescapedWebsiteTitleForSeparateEscapingInTemplate(): void
    {
        $maliciousTitle = '<script>alert(1)</script>';
        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getAllSites')->willReturn([
            'first' => new Site('first', 1, ['base' => 'https://one.example/']),
            'second' => new Site('second', 2, ['base' => 'https://two.example/']),
        ]);
        $siteFinder->method('getSiteByPageId')->willReturn(
            new Site('second', 1, ['base' => 'https://two.example/', 'websiteTitle' => $maliciousTitle]),
        );
        GeneralUtility::addInstance(SiteFinder::class, $siteFinder);

        $item = StatusItem::create($this->pageRow());

        self::assertSame($maliciousTitle, $item->getSiteName());
        self::assertStringNotContainsString('<script>', (string) $item->getSiteIcon());
    }

    #[Test]
    public function getSiteNameFallsBackToIdentifierWhenWebsiteTitleIsNotConfigured(): void
    {
        // CP-36 (#408): Site::getAttribute() throws InvalidArgumentException for a key the site
        // config never set, rather than returning null - websiteTitle is optional and commonly
        // absent (never set by TYPO3's own site setup), so a site without it must not 500 the
        // whole "Recent Updates" widget filter endpoint.
        $siteFinder = $this->createMock(SiteFinder::class);
        $siteFinder->method('getAllSites')->willReturn([
            'first' => new Site('first', 1, ['base' => 'https://one.example/']),
            'second' => new Site('second', 2, ['base' => 'https://two.example/']),
        ]);
        $siteFinder->method('getSiteByPageId')->willReturn(
            new Site('second', 1, ['base' => 'https://two.example/']),
        );
        GeneralUtility::addInstance(SiteFinder::class, $siteFinder);

        $item = StatusItem::create($this->pageRow());

        self::assertSame('second', $item->getSiteName());
    }

    #[Test]
    public function getSiteNameReturnsWebsiteTitleForRecordWithinSite(): void
    {
        $this->writeTwoSiteConfigurations();

        $item = StatusItem::create($this->pageRow());

        self::assertSame('Site One', $item->getSiteName());
        self::assertNotNull($item->getSiteIcon());
    }

    #[Test]
    public function getSiteNameFallsBackToIdentifierWithoutWebsiteTitle(): void
    {
        $this->writeTwoSiteConfigurations();
        $row = $this->pageRow();
        $row['uid'] = 2;

        $item = StatusItem::create($row);

        self::assertSame('two', $item->getSiteName());
    }

    #[Test]
    public function getSiteNameFallsBackToIdentifierForEmptyWebsiteTitle(): void
    {
        $siteWriter = GeneralUtility::makeInstance(SiteWriter::class);
        $siteWriter->write('one', ['rootPageId' => 1, 'base' => 'https://one.example/', 'websiteTitle' => ' ']);
        $siteWriter->write('two', ['rootPageId' => 2, 'base' => 'https://two.example/']);

        $item = StatusItem::create($this->pageRow());

        self::assertSame('one', $item->getSiteName());
    }

    #[Test]
    public function getSiteNameReturnsNullForRecordOutsideAnySite(): void
    {
        $this->writeTwoSiteConfigurations();

        $item = StatusItem::create($this->fileMetadataRow());

        self::assertNull($item->getSiteName());
    }

    #[Test]
    public function getSiteIconReturnsNullForRecordOutsideAnySite(): void
    {
        $this->writeTwoSiteConfigurations();

        $item = StatusItem::create($this->fileMetadataRow());

        self::assertNull($item->getSiteIcon());
    }

    #[Test]
    public function toArrayContainsAllExpectedKeys(): void
    {
        $item = StatusItem::create($this->pageRow());

        $result = $item->toArray();

        self::assertArrayHasKey('data', $result);
        self::assertArrayHasKey('link', $result);
        self::assertArrayHasKey('title', $result);
        self::assertArrayHasKey('status', $result);
        self::assertArrayHasKey('statusIcon', $result);
        self::assertArrayHasKey('recordIcon', $result);
        self::assertArrayHasKey('updated', $result);
        self::assertArrayHasKey('updatedRaw', $result);
        self::assertArrayHasKey('assignee', $result);
        self::assertArrayHasKey('assigneeName', $result);
        self::assertArrayHasKey('assigneeAvatar', $result);
        self::assertArrayHasKey('assignedToCurrentUser', $result);
        self::assertArrayHasKey('comments', $result);
        self::assertArrayHasKey('todo', $result);
        self::assertArrayHasKey('todoShareUrl', $result);
        self::assertArrayHasKey('site', $result);
        self::assertArrayHasKey('siteIcon', $result);

        self::assertSame('Home', $result['title']);
        self::assertSame('In Progress', $result['status']);
        self::assertSame(1, $result['assignee']);
    }

    #[Test]
    public function toArrayFormatsUpdatedRawTimestamp(): void
    {
        $item = StatusItem::create($this->pageRow());

        $result = $item->toArray();

        self::assertMatchesRegularExpression('/^\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}$/', $result['updatedRaw']);
    }

    #[Test]
    public function getPagePathListsTheAncestorsOfAPage(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages_tree.csv');

        $item = StatusItem::create($this->rowOn('pages', 22, 21));

        self::assertSame('Parent › Child', $item->getPagePath());
    }

    #[Test]
    public function getPagePathOfARecordIncludesThePageItIsOn(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages_tree.csv');

        $item = StatusItem::create($this->rowOn('tt_content', 5, 22));

        self::assertSame('Parent › Child › Leaf', $item->getPagePath());
    }

    #[Test]
    public function getPagePathIsEmptyForARecordOutsideTheTree(): void
    {
        $item = StatusItem::create($this->rowOn('sys_file_metadata', 7, 0));

        self::assertSame('', $item->getPagePath());
    }

    #[Test]
    public function toArrayCarriesWhatTheStatusBadgeAndTheActivityColumnNeed(): void
    {
        $array = StatusItem::create($this->pageRow())->toArray();

        // Status 2 = "In Progress", heart / yellow (see status.csv).
        self::assertSame('yellow', $array['statusColor']);
        self::assertSame('heart-yellow', $array['statusIconIdentifier']);
        self::assertSame('2 comments', $array['commentsName']);
        self::assertArrayHasKey('pagePath', $array);
    }

    #[Test]
    public function toArrayLeavesTheBadgeDataEmptyWithoutAStatus(): void
    {
        $row = $this->pageRow();
        $row['tx_ximatypo3contentplanner_status'] = 0;
        $row['tx_ximatypo3contentplanner_comments'] = 0;

        $array = StatusItem::create($row)->toArray();

        self::assertSame('', $array['statusColor']);
        self::assertSame('', $array['statusIconIdentifier']);
        self::assertSame('', $array['commentsName']);
    }

    private function initBackendRequest(): void
    {
        $request = (new ServerRequest('https://example.com/typo3/', 'GET'))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE);
        $request = $request->withAttribute(
            'normalizedParams',
            NormalizedParams::createFromServerParams($request->getServerParams()),
        );
        $GLOBALS['TYPO3_REQUEST'] = $request;
    }

    private function writeTwoSiteConfigurations(): void
    {
        $siteWriter = GeneralUtility::makeInstance(SiteWriter::class);
        $siteWriter->write('one', ['rootPageId' => 1, 'base' => 'https://one.example/', 'websiteTitle' => 'Site One']);
        $siteWriter->write('two', ['rootPageId' => 2, 'base' => 'https://two.example/']);
    }

    /**
     * File metadata records live on pid 0, outside of any site root line.
     *
     * @return array<string, mixed>
     */
    private function fileMetadataRow(): array
    {
        return [
            'uid' => 1,
            'pid' => 0,
            'tablename' => 'sys_file_metadata',
            'title' => 'example.pdf',
            'tstamp' => 1700000000,
            'tx_ximatypo3contentplanner_status' => 2,
            'tx_ximatypo3contentplanner_assignee' => 1,
            'tx_ximatypo3contentplanner_comments' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rowOn(string $table, int $uid, int $pid): array
    {
        return [
            'uid' => $uid,
            'pid' => $pid,
            'tablename' => $table,
            'title' => 'Record '.$uid,
            'tstamp' => 1700000000,
            'tx_ximatypo3contentplanner_status' => 0,
            'tx_ximatypo3contentplanner_assignee' => 0,
            'tx_ximatypo3contentplanner_comments' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pageRow(): array
    {
        return [
            'uid' => 1,
            'pid' => 0,
            'tablename' => 'pages',
            'title' => 'Home',
            'tstamp' => 1700000000,
            'tx_ximatypo3contentplanner_status' => 2,
            'tx_ximatypo3contentplanner_assignee' => 1,
            'tx_ximatypo3contentplanner_comments' => 2,
        ];
    }
}

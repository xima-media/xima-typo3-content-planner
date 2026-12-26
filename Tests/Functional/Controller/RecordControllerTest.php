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
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Core\RequestId;
use TYPO3\CMS\Core\Http\RedirectResponse;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Controller\RecordController;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\PaginatedResult;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\{BackendUserRepository, CommentRepository, RecordRepository};
use Xima\XimaTypo3ContentPlanner\Manager\{ChildCommentAggregationManager, CommentFirstFlowManager};
use Xima\XimaTypo3ContentPlanner\Service\AssigneeContextService;
use Xima\XimaTypo3ContentPlanner\Service\RichText\CommentEditorConfigurationFactory;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * RecordControllerTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class RecordControllerTest extends AbstractFunctionalTestCase
{
    #[Test]
    public function commentsActionReturnsBadRequestWhenParametersMissing(): void
    {
        $this->loginBackendUser(1);

        $response = $this->createController()->commentsAction($this->createRequest([]));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function commentsActionReturnsNotFoundForUnknownRecord(): void
    {
        $this->loginBackendUser(1);

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 99999]),
        );

        self::assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function commentsActionDeniesUserWithoutContentPlannerAccess(): void
    {
        // Editor (uid 2) is a non-admin without any content planner permission.
        $this->loginBackendUser(2);

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function commentsActionReturnsForbiddenWhenRecordAccessIsDenied(): void
    {
        $this->loginBackendUser(1);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');

        // Page uid 4 has a pid pointing at a non-existent parent page, so
        // BackendUtility::readPageAccess() cannot resolve it - even for an admin.
        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 4]),
        );

        self::assertSame(403, $response->getStatusCode());
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function sortDirectionProvider(): iterable
    {
        yield 'lowercase asc' => ['asc', 'ASC'];
        yield 'uppercase ASC' => ['ASC', 'ASC'];
        yield 'unknown value' => ['sideways', 'DESC'];
        yield 'array' => [['ASC'], 'DESC'];
    }

    #[Test]
    #[DataProvider('sortDirectionProvider')]
    public function commentsActionNormalisesTheSortDirection(mixed $sortComments, string $expected): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1, 'sortComments' => $sortComments]),
        );

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('value="'.$expected.'" selected', $payload['result']);
    }

    #[Test]
    public function commentsActionRendersOpenCommentsForAuthorizedUser(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Open comment', $payload['result']);
        self::assertStringNotContainsString('>Resolved comment<', $payload['result']);
        // The filter leaves it out but says so, with a way to show it.
        self::assertStringContainsString('data-comment-show-resolved', $payload['result']);
    }

    #[Test]
    public function commentsActionIncludesResolvedCommentsWhenRequested(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1, 'showResolvedComments' => 1]),
        );

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Resolved comment', $payload['result']);
    }

    #[Test]
    public function commentsActionFiltersToOnlyTodoCommentsWhenRequested(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1, 'showTodoComments' => 1]),
        );

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Todo comment', $payload['result']);
        self::assertStringNotContainsString('Open comment', $payload['result']);
    }

    #[Test]
    public function commentsActionShowsAllCommentsWhenTodoFilterNotRequested(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Todo comment', $payload['result']);
        self::assertStringContainsString('Open comment', $payload['result']);
    }

    #[Test]
    public function commentsActionOffersTheShowFilterAsRadiosWithOpenSelectedByDefault(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        $result = json_decode((string) $response->getBody(), true)['result'];
        self::assertMatchesRegularExpression('#name="show" value="open"[^>]*checked#', $result);
        self::assertDoesNotMatchRegularExpression('#name="show" value="todo"[^>]*checked#', $result);
        self::assertDoesNotMatchRegularExpression('#name="show" value="all"[^>]*checked#', $result);
    }

    #[Test]
    public function commentsActionRendersAToggleThatControlsTheFilterColumn(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        $result = json_decode((string) $response->getBody(), true)['result'];
        self::assertMatchesRegularExpression('#<button[^>]*data-comment-filter-toggle[^>]*aria-controls="content-planner-comment-filter-panel"#', $result);
        self::assertMatchesRegularExpression('#<aside[^>]*id="content-planner-comment-filter-panel"#', $result);
        self::assertStringNotContainsString('content-planner-comment-filter-toggle__badge', $result);
    }

    #[Test]
    public function commentsActionMarksTheClosedFilterWhenItNarrowsTheList(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1, 'show' => 'todo']),
        );

        self::assertStringContainsString('content-planner-comment-filter-toggle__badge', json_decode((string) $response->getBody(), true)['result']);
    }

    #[Test]
    public function commentsActionShowsOnlyCommentsWithTodosForTheTodoChoice(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1, 'show' => 'todo']),
        );

        $result = json_decode((string) $response->getBody(), true)['result'];
        self::assertStringContainsString('Todo comment', $result);
        self::assertStringNotContainsString('Open comment', $result);
        self::assertMatchesRegularExpression('#name="show" value="todo"[^>]*checked#', $result);
    }

    #[Test]
    public function commentsActionAlsoShowsResolvedCommentsForTheAllChoice(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1, 'show' => 'all']),
        );

        $result = json_decode((string) $response->getBody(), true)['result'];
        self::assertStringContainsString('Resolved comment', $result);
        self::assertStringContainsString('Open comment', $result);
        self::assertMatchesRegularExpression('#name="show" value="all"[^>]*checked#', $result);
    }

    #[Test]
    public function commentsActionRendersOneClickButtonWhenADefaultStatusExists(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages_status_less.csv');
        $this->importSharedDataSet('status_default.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 20]),
        );

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('data-status-uid="1"', $payload['result']);
        self::assertStringNotContainsString('data-comment-status-picker', $payload['result']);
    }

    #[Test]
    public function commentsActionRendersPickerFallbackWithoutADefaultStatus(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages_status_less.csv');
        $this->importSharedDataSet('status.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 20]),
        );

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('data-comment-status-picker', $payload['result']);
    }

    #[Test]
    public function commentsActionOffersAStatusSwitchInsteadOfCommentFirstWhenRecordAlreadyHasAStatus(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importSharedDataSet('status_default.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        // No comment-first picker (that one is required and for status-less records) ...
        self::assertStringNotContainsString('content-planner-comment-status-picker', $payload['result']);
        self::assertStringContainsString('data-status-uid=""', $payload['result']);
        // ... but the optional switch to another status.
        self::assertStringContainsString('content-planner-comment-status-change', $payload['result']);
    }

    // ==================== commentsAction: aggregated child comments (CP-29, #328) ====================

    #[Test]
    public function commentsActionOmitsChildCommentsByDefault(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->enableExtensionFeature('registerAdditionalRecordTables', ['sys_file_metadata']);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments.csv');

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('Child record comment', $payload['result']);
    }

    #[Test]
    public function commentsActionIncludesChildCommentsWhenUserSettingIsEnabled(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->enableExtensionFeature('registerAdditionalRecordTables', ['sys_file_metadata']);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments.csv');

        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];
        $backendUser->uc['contentPlanner']['includeChildComments'] = true;

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Child record comment', $payload['result']);
    }

    #[Test]
    public function commentsActionSortsChildCommentsInLineWithTheRecordsOwnComments(): void
    {
        // CP-29 (#328): child comments are part of the same conversation, so they belong in the
        // list's chronological order rather than in a section of their own below it.
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->enableExtensionFeature('registerAdditionalRecordTables', ['sys_file_metadata']);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments_interleaved.csv');

        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];
        $backendUser->uc['contentPlanner']['includeChildComments'] = true;

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        $result = json_decode((string) $response->getBody(), true)['result'];

        $newer = strpos($result, 'Newer page comment');
        $child = strpos($result, 'Child record comment');
        $older = strpos($result, 'Older page comment');
        self::assertIsInt($newer);
        self::assertIsInt($child);
        self::assertIsInt($older);
        // Newest first (the default sort), with the child comment in its chronological place.
        self::assertGreaterThan($newer, $child);
        self::assertGreaterThan($child, $older);
        // The marker that tells the reader which record a child comment sits on.
        self::assertStringContainsString('content-planner-comment__record', $result);
    }

    /**
     * The repository sorts root comments by last_activity, so a thread with a fresh reply floats
     * to the top. Merging child comments in must keep that key - sorting the merged list by
     * crdate instead would silently reshuffle the record's own comments.
     */
    #[Test]
    public function commentsActionKeepsTheLastActivityOrderWhenMergingChildComments(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->enableExtensionFeature('registerAdditionalRecordTables', ['sys_file_metadata']);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments_activity.csv');

        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];
        $backendUser->uc['contentPlanner']['includeChildComments'] = true;

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        $result = json_decode((string) $response->getBody(), true)['result'];

        // crdate 500 but last_activity 2000 through its reply, so it stays above the child
        // comment at crdate 1000.
        self::assertGreaterThan(
            strpos($result, 'Old page comment with a fresh reply'),
            strpos($result, 'Child record comment'),
        );
    }

    #[Test]
    public function commentsActionSortsChildCommentsInLineWhenSortedOldestFirst(): void
    {
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->enableExtensionFeature('registerAdditionalRecordTables', ['sys_file_metadata']);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments_interleaved.csv');

        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];
        $backendUser->uc['contentPlanner']['includeChildComments'] = true;

        $response = $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1, 'sortComments' => 'ASC']),
        );

        $result = json_decode((string) $response->getBody(), true)['result'];

        self::assertGreaterThan(strpos($result, 'Older page comment'), strpos($result, 'Child record comment'));
        self::assertGreaterThan(strpos($result, 'Child record comment'), strpos($result, 'Newer page comment'));
    }

    #[Test]
    public function commentsActionKeepsOwnCommentCountUnaffectedByChildComments(): void
    {
        // Regression guard (CP-29, #328): aggregation is a view concern only. The page's own
        // comment counter (tx_ximatypo3contentplanner_comments) must stay exactly what the page's
        // own comments produce, whether or not child comments exist or are toggled on.
        $this->loginBackendUser(1);
        $this->setUpBackendRequest();
        $this->enableExtensionFeature('registerAdditionalRecordTables', ['sys_file_metadata']);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/child_comments.csv');

        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];
        $backendUser->uc['contentPlanner']['includeChildComments'] = true;

        $this->createController()->commentsAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        $page = $this->get(RecordRepository::class)->findByUid('pages', 1);
        self::assertIsArray($page);
        // Fixture value from pages.csv, unrelated to the child comment added on sys_file_metadata.
        self::assertSame(1, (int) $page[Configuration::FIELD_COMMENTS]);
    }

    #[Test]
    public function shareActionReturnsBadRequestWhenParametersMissing(): void
    {
        $this->loginBackendUser(1);

        $response = $this->createController()->shareAction($this->createRequest([]));

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function shareActionDeniesUserWithoutContentPlannerAccess(): void
    {
        // Editor (uid 2) is a non-admin without any content planner permission.
        $this->loginBackendUser(2);

        $response = $this->createController()->shareAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function shareActionReturnsNotFoundForUnknownRecord(): void
    {
        $this->loginBackendUser(1);

        $response = $this->createController()->shareAction(
            $this->createRequest(['table' => 'pages', 'uid' => 99999]),
        );

        self::assertSame(404, $response->getStatusCode());
    }

    #[Test]
    public function shareActionReturnsForbiddenWhenRecordAccessIsDenied(): void
    {
        $this->loginBackendUser(1);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');

        // Page uid 4 has a pid pointing at a non-existent parent page, so
        // BackendUtility::readPageAccess() cannot resolve it - even for an admin.
        $response = $this->createController()->shareAction(
            $this->createRequest(['table' => 'pages', 'uid' => 4]),
        );

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function shareActionRedirectsToRecordLinkForAuthorizedRecord(): void
    {
        $this->loginBackendUser(1);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');

        $response = $this->createController()->shareAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1]),
        );

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString('id=1', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function shareActionCarriesTheRequestedModalTabInTheRedirect(): void
    {
        $this->loginBackendUser(1);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');

        $response = $this->createController()->shareAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1, 'tab' => 'assignee']),
        );

        self::assertStringContainsString('tx_contentplanner_tab=assignee', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function shareActionIgnoresAnUnknownModalTab(): void
    {
        $this->loginBackendUser(1);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');

        $response = $this->createController()->shareAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1, 'tab' => 'bogus']),
        );

        self::assertStringNotContainsString('tx_contentplanner_tab', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function shareActionIncludesUnresolvedCommentParamWhenCommentMatchesRecord(): void
    {
        $this->loginBackendUser(1);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->shareAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1, 'comment' => 1]),
        );

        $location = $response->getHeaderLine('Location');
        self::assertStringContainsString('tx_contentplanner_comment=1', $location);
        self::assertStringNotContainsString('tx_contentplanner_comment_resolved', $location);
    }

    #[Test]
    public function shareActionIncludesResolvedCommentParamWhenCommentIsResolved(): void
    {
        $this->loginBackendUser(1);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->shareAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1, 'comment' => 2]),
        );

        self::assertStringContainsString('tx_contentplanner_comment_resolved=1', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function shareActionIgnoresCommentParamWhenCommentDoesNotMatchRecord(): void
    {
        $this->loginBackendUser(1);
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/comments.csv');

        $response = $this->createController()->shareAction(
            $this->createRequest(['table' => 'pages', 'uid' => 1, 'comment' => 999]),
        );

        self::assertStringNotContainsString('tx_contentplanner_comment=', $response->getHeaderLine('Location'));
    }

    #[Test]
    public function latestActionReturnsTheTwentyLatestMappedResults(): void
    {
        $this->loginBackendUser(1);

        $recordRepository = $this->createMock(RecordRepository::class);
        $recordRepository->expects(self::once())
            ->method('findAllByFilter')
            ->with(null, null, null, null, null, 20)
            ->willReturn(new PaginatedResult([
                [
                    'uid' => 1,
                    'pid' => 0,
                    'tstamp' => 1000,
                    'tablename' => 'pages',
                    'title' => 'Home',
                    Configuration::FIELD_STATUS => 2,
                    Configuration::FIELD_ASSIGNEE => 1,
                    Configuration::FIELD_COMMENTS => 0,
                ],
            ], false));

        $response = $this->createController($recordRepository)->latestAction();

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($payload['hasMore']);
        self::assertCount(1, $payload['items']);
        self::assertSame('Home', $payload['items'][0]['title']);
    }

    #[Test]
    public function latestActionSurfacesHasMoreFromRepository(): void
    {
        $this->loginBackendUser(1);

        $recordRepository = $this->createMock(RecordRepository::class);
        $recordRepository->expects(self::once())
            ->method('findAllByFilter')
            ->willReturn(new PaginatedResult([
                [
                    'uid' => 1,
                    'pid' => 0,
                    'tstamp' => 1000,
                    'tablename' => 'pages',
                    'title' => 'Home',
                    Configuration::FIELD_STATUS => 2,
                    Configuration::FIELD_ASSIGNEE => 1,
                    Configuration::FIELD_COMMENTS => 0,
                ],
            ], true));

        $response = $this->createController($recordRepository)->latestAction();

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($payload['hasMore']);
    }

    #[Test]
    public function latestActionDeniesUserWithoutContentPlannerAccess(): void
    {
        // Editor (uid 2) is a non-admin without any content planner permission.
        $this->loginBackendUser(2);

        $recordRepository = $this->createMock(RecordRepository::class);
        $recordRepository->expects(self::never())->method('findAllByFilter');

        $response = $this->createController($recordRepository)->latestAction();

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function latestActionReturnsAnEmptyListWhenThereAreNoRecords(): void
    {
        $this->loginBackendUser(1);

        $recordRepository = $this->createMock(RecordRepository::class);
        $recordRepository->method('findAllByFilter')->willReturn(new PaginatedResult([], false));

        $response = $this->createController($recordRepository)->latestAction();

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($payload['hasMore']);
        self::assertSame([], $payload['items']);
    }

    #[Test]
    public function userSettingActionReturnsBadRequestForDisallowedKey(): void
    {
        $this->loginBackendUser(1);

        $response = $this->createController()->userSettingAction(
            $this->createRequest(['key' => 'notAllowed', 'value' => '1']),
        );

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function userSettingActionReturnsBadRequestForInvalidValue(): void
    {
        $this->loginBackendUser(1);

        $response = $this->createController()->userSettingAction(
            $this->createRequest(['key' => 'repliesExpanded', 'value' => 'yes']),
        );

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function userSettingActionPersistsValidSetting(): void
    {
        $this->loginBackendUser(1);

        $response = $this->createController()->userSettingAction(
            $this->createRequest(['key' => 'repliesExpanded', 'value' => '1']),
        );

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('repliesExpanded', $payload['key']);
        self::assertTrue($payload['value']);

        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];
        self::assertTrue($backendUser->uc['contentPlanner']['repliesExpanded']);
    }

    #[Test]
    public function userSettingActionPersistsIncludeChildCommentsSetting(): void
    {
        $this->loginBackendUser(1);

        $response = $this->createController()->userSettingAction(
            $this->createRequest(['key' => 'includeChildComments', 'value' => '1']),
        );

        $payload = json_decode((string) $response->getBody(), true);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('includeChildComments', $payload['key']);
        self::assertTrue($payload['value']);

        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];
        self::assertTrue($backendUser->uc['contentPlanner']['includeChildComments']);
    }

    #[Test]
    public function userSettingActionIncludeChildCommentsDefaultsToFalseWhenNeverSet(): void
    {
        $this->loginBackendUser(1);

        /** @var BackendUserAuthentication $backendUser */
        $backendUser = $GLOBALS['BE_USER'];

        self::assertFalse((bool) ($backendUser->uc['contentPlanner']['includeChildComments'] ?? false));
    }

    private function createController(?RecordRepository $recordRepository = null): RecordController
    {
        return new RecordController(
            $recordRepository ?? $this->get(RecordRepository::class),
            $this->get(CommentRepository::class),
            $this->get(BackendUserRepository::class),
            $this->get(RequestId::class),
            $this->get(CommentEditorConfigurationFactory::class),
            $this->get(CommentFirstFlowManager::class),
            $this->get(ChildCommentAggregationManager::class),
            $this->get(AssigneeContextService::class),
        );
    }

    /**
     * @param array<string, mixed> $queryParams
     */
    private function createRequest(array $queryParams): ServerRequestInterface
    {
        $request = $this->createMock(ServerRequestInterface::class);
        $request->method('getQueryParams')->willReturn($queryParams);

        return $request;
    }
}

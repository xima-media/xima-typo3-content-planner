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

namespace Xima\XimaTypo3ContentPlanner\Tests\Functional\EventListener;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Backend\RecordList\DatabaseRecordList;
use TYPO3\CMS\Backend\RecordList\Event\ModifyRecordListTableActionsEvent;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use Xima\XimaTypo3ContentPlanner\EventListener\ModifyRecordListTableActionsListener;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;
use Xima\XimaTypo3ContentPlanner\Utility\Security\PermissionUtility;

/**
 * ModifyRecordListTableActionsListenerTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class ModifyRecordListTableActionsListenerTest extends AbstractFunctionalTestCase
{
    private ModifyRecordListTableActionsListener $subject;

    protected function setUp(): void
    {
        parent::setUp();
        PermissionUtility::resetCache();
        $this->importSharedDataSet('status.csv');
        $this->importCSVDataSet(__DIR__.'/Fixtures/pages.csv');
        $this->loginBackendUser();
        $this->setUpBackendRequest('web_list', ['id' => 1]);
        $this->subject = $this->get(ModifyRecordListTableActionsListener::class);
    }

    protected function tearDown(): void
    {
        PermissionUtility::resetCache();
        parent::tearDown();
    }

    #[Test]
    public function addsStatusActionForRegisteredTable(): void
    {
        $event = $this->createEvent('pages');

        $this->subject->__invoke($event);

        self::assertTrue($event->hasAction('Status'));
        self::assertStringContainsString('dropdown-menu', (string) $event->getAction('Status'));
    }

    /**
     * CP-14 (#318): the dropdown toggle must expose a real accessible name (the
     * placeholder `title="test"` regressed this to an untranslated, meaningless value)
     * and an explicit aria-label, not just a bare title.
     */
    #[Test]
    public function statusDropdownToggleHasAccessibleNameAndAriaLabel(): void
    {
        $event = $this->createEvent('pages');

        $this->subject->__invoke($event);

        $action = (string) $event->getAction('Status');

        self::assertStringNotContainsString('title="test"', $action);
        self::assertMatchesRegularExpression('/aria-label="[^"]+"/', $action);
    }

    #[Test]
    public function addsNoActionForUnregisteredTable(): void
    {
        $event = $this->createEvent('sys_news');

        $this->subject->__invoke($event);

        self::assertFalse($event->hasAction('Status'));
    }

    #[Test]
    public function skipsWhenStatusActionAlreadyPresent(): void
    {
        $recordList = $this->get(DatabaseRecordList::class);
        $recordList->id = 1;
        $recordList->table = '';
        $event = new ModifyRecordListTableActionsEvent(['Status' => 'existing'], 'pages', [1], $recordList);

        $this->subject->__invoke($event);

        self::assertSame('existing', $event->getAction('Status'));
    }

    #[Test]
    public function rendersMultiRecordSelectionActionsWithoutListedRecordIds(): void
    {
        $event = $this->createEvent('pages', [1, 2, 3]);

        $this->subject->__invoke($event);

        $action = (string) $event->getAction('Status');
        self::assertStringNotContainsString('<a ', $action);
        self::assertSame(
            [
                ['idField' => 'uid', 'tableName' => 'pages', 'field' => 'tx_ximatypo3contentplanner_status', 'status' => 1],
                ['idField' => 'uid', 'tableName' => 'pages', 'field' => 'tx_ximatypo3contentplanner_status', 'status' => 2],
                ['idField' => 'uid', 'tableName' => 'pages', 'field' => 'tx_ximatypo3contentplanner_status', 'status' => 3],
                ['idField' => 'uid', 'tableName' => 'pages', 'field' => 'tx_ximatypo3contentplanner_status', 'status' => 0],
            ],
            $this->extractActionConfigs($action),
        );
    }

    #[Test]
    public function rendersEntriesAsButtonsAndLabelsTheIconOnlyToggle(): void
    {
        $event = $this->createEvent('pages');

        $this->subject->__invoke($event);

        $action = (string) $event->getAction('Status');
        self::assertSame(4, substr_count($action, '<button type="button" class="dropdown-item'));
        self::assertMatchesRegularExpression('/<button type="button"[^>]*dropdown-toggle[^>]*aria-label="Content Status"/', $action);
    }

    #[Test]
    public function escapesStatusTitle(): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/status_with_markup.csv');
        $event = $this->createEvent('pages');

        $this->subject->__invoke($event);

        $action = (string) $event->getAction('Status');
        self::assertStringNotContainsString('<b>x</b>', $action);
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $action);
    }

    #[Test]
    public function offersOnlyAllowedStatusesAndNoResetWithoutUnsetPermission(): void
    {
        $this->loginRestrictedUser(31);
        $event = $this->createEvent('pages');

        $this->subject->__invoke($event);

        self::assertSame([1], array_column($this->extractActionConfigs((string) $event->getAction('Status')), 'status'));
    }

    #[Test]
    public function offersResetWithUnsetPermission(): void
    {
        $this->loginRestrictedUser(32);
        $event = $this->createEvent('pages');

        $this->subject->__invoke($event);

        self::assertSame([1, 2, 3, 0], array_column($this->extractActionConfigs((string) $event->getAction('Status')), 'status'));
    }

    #[Test]
    public function addsNoActionWhenCoreOffersNoEditAction(): void
    {
        $event = $this->createEvent('pages', [1], []);

        $this->subject->__invoke($event);

        self::assertFalse($event->hasAction('Status'));
    }

    #[Test]
    public function addsNoActionWithoutTablePermission(): void
    {
        $this->loginRestrictedUser(33);
        $event = $this->createEvent('pages');

        $this->subject->__invoke($event);

        self::assertFalse($event->hasAction('Status'));
    }

    private function loginRestrictedUser(int $userUid): void
    {
        $this->importCSVDataSet(__DIR__.'/Fixtures/be_groups_bulk_status.csv');
        $backendUser = $this->setUpBackendUser($userUid);
        $GLOBALS['LANG'] = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($backendUser);
        PermissionUtility::resetCache();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractActionConfigs(string $action): array
    {
        preg_match_all('/data-multi-record-selection-action-config="([^"]*)"/', $action, $matches);

        return array_map(
            static fn (string $config): array => json_decode(html_entity_decode($config, \ENT_QUOTES | \ENT_HTML5), true, 512, \JSON_THROW_ON_ERROR),
            $matches[1],
        );
    }

    /**
     * @param int[]                 $recordIds
     * @param array<string, string> $actions
     */
    private function createEvent(string $table, array $recordIds = [1], array $actions = ['edit' => '<button>edit</button>']): ModifyRecordListTableActionsEvent
    {
        $recordList = $this->get(DatabaseRecordList::class);
        $recordList->id = 1;
        $recordList->table = '';

        return new ModifyRecordListTableActionsEvent($actions, $table, $recordIds, $recordList);
    }
}

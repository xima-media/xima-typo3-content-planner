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
use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;
use TYPO3\CMS\Backend\Controller\Event\AfterPageTreeItemsPreparedEvent;
use TYPO3\CMS\Backend\Dto\Tree\Label\Label;
use TYPO3\CMS\Backend\Dto\Tree\Status\StatusInformation;
use TYPO3\CMS\Core\Database\ConnectionPool;
use Xima\XimaTypo3ContentPlanner\Configuration;
use Xima\XimaTypo3ContentPlanner\Domain\Model\Dto\RecordState;
use Xima\XimaTypo3ContentPlanner\Domain\Repository\RecordStateRepository;
use Xima\XimaTypo3ContentPlanner\EventListener\AfterPageTreeItemsPreparedListener;
use Xima\XimaTypo3ContentPlanner\Tests\Functional\AbstractFunctionalTestCase;

/**
 * AfterPageTreeItemsPreparedListenerTest.
 *
 * @author Konrad Michalik <hej@konradmichalik.dev>
 * @license GPL-2.0-or-later
 */
final class AfterPageTreeItemsPreparedListenerTest extends AbstractFunctionalTestCase
{
    private AfterPageTreeItemsPreparedListener $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS'][Configuration::EXT_KEY][Configuration::FEATURE_TREE_STATUS_INFORMATION] = 'comments';
        $this->importSharedDataSet('status.csv');
        $this->loginBackendUser();
        $this->setUpBackendRequest('pagetree');
        $this->subject = $this->get(AfterPageTreeItemsPreparedListener::class);
    }

    #[Test]
    public function appliesStatusLabelForPageWithStatus(): void
    {
        $this->givenState(1, 1);
        $event = $this->createEvent([
            ['_page' => ['uid' => 1]],
        ]);

        $this->subject->__invoke($event);

        $items = $event->getItems();
        self::assertArrayHasKey('labels', $items[0]);
        self::assertInstanceOf(Label::class, $items[0]['labels'][0]);
        self::assertSame('Draft', $items[0]['labels'][0]->label);
        // The tree keeps the palette colour: the 4px label has no text, so the edge tone's darkening
        // would turn yellow into brown and teal into green.
        self::assertSame('#64bbc8', $items[0]['labels'][0]->color);
    }

    #[Test]
    public function appliesEmptyLabelWorkaroundForPageWithoutStatus(): void
    {
        $event = $this->createEvent([
            ['_page' => ['uid' => 2]],
        ]);

        $this->subject->__invoke($event);

        $items = $event->getItems();
        self::assertInstanceOf(Label::class, $items[0]['labels'][0]);
        self::assertSame('', $items[0]['labels'][0]->label);
        self::assertSame('inherit', $items[0]['labels'][0]->color);
    }

    #[Test]
    public function statusLabelOutranksLabelsFromOtherSources(): void
    {
        // The tree renders only the highest-priority label per node. Core appends the
        // TSconfig label (priority 0) and the background color label (priority -1)
        // before this event is dispatched, so both already sit in front of ours.
        $this->givenState(1, 1);
        $event = $this->createEvent([
            [
                '_page' => ['uid' => 1],
                'labels' => [
                    new Label(label: 'Color: #00ff00', color: '#00ff00', priority: -1),
                    new Label(label: 'TSconfig', color: '#ff0000'),
                ],
            ],
        ]);

        $this->subject->__invoke($event);

        $items = $event->getItems();
        self::assertSame('Draft', $this->winningLabel($items[0]['labels'])->label);
    }

    #[Test]
    public function emptyLabelWorkaroundDoesNotOutrankLabelsFromOtherSources(): void
    {
        $event = $this->createEvent([
            [
                '_page' => ['uid' => 2],
                'labels' => [
                    new Label(label: 'Color: #00ff00', color: '#00ff00', priority: -1),
                ],
            ],
        ]);

        $this->subject->__invoke($event);

        $items = $event->getItems();
        self::assertSame('Color: #00ff00', $this->winningLabel($items[0]['labels'])->label);
    }

    #[Test]
    public function ignoresUnknownStatusUid(): void
    {
        $this->givenState(1, 999);
        $event = $this->createEvent([
            ['_page' => ['uid' => 1]],
        ]);

        $this->subject->__invoke($event);

        $items = $event->getItems();
        self::assertArrayNotHasKey('labels', $items[0]);
    }

    #[Test]
    public function addsStatusInformationWhenCommentsPresentAndFeatureEnabled(): void
    {
        $this->givenState(1, 2, openComments: 4);
        $event = $this->createEvent([
            ['_page' => ['uid' => 1]],
        ]);

        $this->subject->__invoke($event);

        $items = $event->getItems();
        self::assertArrayHasKey('statusInformation', $items[0]);
        self::assertNotEmpty($items[0]['statusInformation']);
    }

    #[Test]
    public function leavesItemsUntouchedWhenNoPageData(): void
    {
        $event = $this->createEvent([
            ['_page' => []],
        ]);

        $this->subject->__invoke($event);

        $items = $event->getItems();
        self::assertSame('', $items[0]['labels'][0]->label);
    }

    #[Test]
    public function readsTheStateOfAllPagesOfTheTreeAndIgnoresTheLegacyColumn(): void
    {
        $this->givenState(1, 1);
        $this->givenState(3, 2);
        $event = $this->createEvent([
            ['_page' => ['uid' => 1, Configuration::FIELD_STATUS => 2]],
            ['_page' => ['uid' => 2, Configuration::FIELD_STATUS => 2]],
            ['_page' => ['uid' => 3]],
        ]);

        $this->subject->__invoke($event);

        $items = $event->getItems();
        self::assertSame('Draft', $this->winningLabel($items[0]['labels'])->label);
        self::assertSame('', $this->winningLabel($items[1]['labels'])->label);
        self::assertNotSame('', $this->winningLabel($items[2]['labels'])->label);
    }

    #[Test]
    public function countsOnlyOpenCommentsOfThePage(): void
    {
        $this->givenState(1, 1, openComments: 2, resolvedComments: 3);
        $event = $this->createEvent([['_page' => ['uid' => 1]]]);

        $this->subject->__invoke($event);

        $items = $event->getItems();
        $information = $items[0]['statusInformation'][0];
        self::assertInstanceOf(StatusInformation::class, $information);
        self::assertStringStartsWith('2 ', $information->label);
    }

    private function givenState(int $uid, int $status, int $openComments = 0, int $resolvedComments = 0): void
    {
        $this->get(RecordStateRepository::class)->save(new RecordState('pages', $uid, $status));

        $connection = $this->get(ConnectionPool::class)->getConnectionForTable('tx_ximatypo3contentplanner_comment');
        foreach ([0 => $openComments, 1700000000 => $resolvedComments] as $resolvedDate => $count) {
            for ($i = 0; $i < $count; ++$i) {
                $connection->insert('tx_ximatypo3contentplanner_comment', [
                    'foreign_table' => 'pages',
                    'foreign_uid' => $uid,
                    'content' => 'comment',
                    'resolved_date' => $resolvedDate,
                ]);
            }
        }
    }

    /**
     * Mirrors the core tree rendering, which sorts labels by priority descending
     * (stable) and paints only the first one.
     *
     * @see typo3/cms-backend/Resources/Public/JavaScript/tree/tree.js getNodeLabels()
     *
     * @param array<int, Label> $labels
     */
    private function winningLabel(array $labels): Label
    {
        usort($labels, static fn (Label $a, Label $b): int => $b->priority - $a->priority);

        return $labels[0];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    private function createEvent(array $items): AfterPageTreeItemsPreparedEvent
    {
        // TYPO3 14.3.7 added a $searchQuery constructor argument between $request and
        // $items; ^14.3 can still resolve to an earlier patch release without it.
        $reflection = new ReflectionClass(AfterPageTreeItemsPreparedEvent::class);
        $request = $this->createMock(ServerRequestInterface::class);
        $arguments = 3 === $reflection->getConstructor()?->getNumberOfParameters()
            ? [$request, null, $items]
            : [$request, $items];

        return $reflection->newInstanceArgs($arguments);
    }
}

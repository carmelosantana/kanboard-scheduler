<?php

require_once 'tests/units/Base.php';

use Kanboard\Plugin\SchedulerPlugin\Model\SchedulerLogModel;
use KanboardTests\units\Base;

class SchedulerLogModelTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/schema.php';
        scheduler_test_schema($this->container['db']->getConnection());
    }

    public function testCreateRecordFinishAndRead()
    {
        $m = new SchedulerLogModel($this->container);

        $runId = $m->createRun('cli', false);
        $this->assertGreaterThan(0, $runId);

        $m->recordMove($runId, 7, 42, 1000, 2000, 'roll-forward');
        $m->recordMove($runId, 7, 43, 1000, 3000, 'de-clump');
        $m->finishRun($runId, 2);

        $runs = $m->getRecentRuns(10);
        $this->assertCount(1, $runs);
        $this->assertSame(2, (int) $runs[0]['moved_count']);
        $this->assertSame('cli', $runs[0]['trigger']);
        $this->assertSame(0, (int) $runs[0]['is_dry_run']);
        $this->assertGreaterThan(0, (int) $runs[0]['finished_at']);

        $moves = $m->getMovesForRun($runId);
        $this->assertCount(2, $moves);
        $this->assertSame(42, (int) $moves[0]['task_id']);
        $this->assertSame('de-clump', $moves[1]['reason']);
    }

    public function testRecentRunsDescendingLimited()
    {
        $m = new SchedulerLogModel($this->container);
        $first = $m->createRun('web', false);
        $second = $m->createRun('manual', true);

        $runs = $m->getRecentRuns(1);
        $this->assertCount(1, $runs);
        $this->assertSame($second, (int) $runs[0]['id']);
    }

    // Catches an ignored limit or offset, and a page that changes order.
    public function testRunsAndMovesPage()
    {
        $m = new SchedulerLogModel($this->container);
        $runs = [$m->createRun('cli', false), $m->createRun('cli', false), $m->createRun('cli', false)];
        foreach ([41, 42, 43] as $task) {
            $m->recordMove($runs[0], 7, $task, 1000, 2000, 'roll-forward');
        }
        $m->recordMove($runs[1], 7, 99, 1000, 2000, 'roll-forward');

        $this->assertSame([$runs[1]], array_map('intval', array_column($m->getRecentRuns(1, 1), 'id')));
        $this->assertSame([42, 43], array_map('intval', array_column($m->getMovesForRun($runs[0], 2, 1), 'task_id')));
        $this->assertCount(3, $m->getMovesForRun($runs[0]));
        $this->assertTrue($m->runExists($runs[2]));
        $this->assertFalse($m->runExists($runs[2] + 1));
    }
}

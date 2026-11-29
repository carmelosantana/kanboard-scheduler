<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\SchedulerPlugin\Controller\SchedulerController;
use Kanboard\Plugin\SchedulerPlugin\Model\SchedulerRunner;
use Kanboard\Plugin\SchedulerPlugin\Model\SchedulerConfigModel;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\TaskCreationModel;
use KanboardTests\units\Base;

class SchedulerControllerTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/schema.php';
        scheduler_test_schema($this->container['db']->getConnection());
        $this->container['schedulerConfigModel'] = function ($c) { return new SchedulerConfigModel($c); };
        $this->container['schedulerLogModel'] = function ($c) { return new \Kanboard\Plugin\SchedulerPlugin\Model\SchedulerLogModel($c); };
        $this->container['schedulerRunner'] = function ($c) { return new SchedulerRunner($c); };
    }

    public function testRunNowRefusesWithoutConfirmation(): void
    {
        [$taskId, $due] = $this->createOverdueTask();
        $this->setRunRequest('POST');
        try {
            (new SchedulerController($this->container))->run();
            $refused = false;
        } catch (AccessForbiddenException) {
            $refused = true;
        }

        $this->assertSame($due, (int) $this->container['taskFinderModel']->getById($taskId)['date_due']);
        $this->assertCount(0, $this->container['db']->table('scheduler_runs')->findAll());
        $this->assertTrue($refused);
    }

    public function testRunNowRefusesGet(): void
    {
        $this->setRunRequest('GET', ['confirmed' => '1']);
        $this->expectException(AccessForbiddenException::class);
        (new SchedulerController($this->container))->run();
    }

    public function testConfirmedRunNowMovesTasks(): void
    {
        [$taskId] = $this->createOverdueTask();
        $this->setRunRequest('POST', ['confirmed' => '1']);
        (new SchedulerController($this->container))->run();

        $this->assertSame(strtotime('today'), (int) $this->container['taskFinderModel']->getById($taskId)['date_due']);
        $this->assertCount(1, $this->container['db']->table('scheduler_moves')->findAll());
    }

    public function testManualDryRunProducesCountWithoutWriting(): void
    {
        [$taskId, $due] = $this->createOverdueTask();
        $this->setRunRequest('POST', [], ['dry_run' => '1']);
        (new SchedulerController($this->container))->run();

        $this->assertSame('Dry run: 1 task(s) would be rescheduled.', $this->container['flash']->getMessage('success'));
        $this->assertSame($due, (int) $this->container['taskFinderModel']->getById($taskId)['date_due']);
        $this->assertCount(0, $this->container['db']->table('scheduler_moves')->findAll());
    }

    public function testConfirmRunRequiresAdmin(): void
    {
        $this->expectException(AccessForbiddenException::class);
        (new SchedulerController($this->container))->confirmRun();
    }

    private function createOverdueTask(): array
    {
        $this->container['configModel']->save([
            SchedulerConfigModel::MASTER => '1',
            SchedulerConfigModel::WORKING_DAYS => '1,2,3,4,5,6,7',
        ]);
        $project = (new ProjectModel($this->container))->create(['name' => 'P']);
        $this->container['schedulerConfigModel']->setProjectEnabled($project, true);
        $due = strtotime('5 days ago midnight');
        $task = (new TaskCreationModel($this->container))->create([
            'project_id' => $project, 'title' => 'Overdue', 'date_due' => $due,
        ]);
        return [$task, $due];
    }

    private function setRunRequest(string $method, array $post = [], array $query = []): void
    {
        $this->container['userSession']->initialize($this->container['userModel']->getByUsername('admin'));
        $post['csrf_token'] = $this->container['token']->getCSRFToken();
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => $method,
            'SCRIPT_NAME' => '/index.php',
        ], $query, $post);
        $this->container['response'] = $this->createMock(Response::class);
    }
}

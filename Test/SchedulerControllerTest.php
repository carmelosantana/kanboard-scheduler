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

    // Catches Run now and Preview ignoring a custom role that may update only its assigned tasks.
    public function testRunNowLeavesTasksTheAdminMayNotUpdate(): void
    {
        [$taskId, $due] = $this->createOverdueTask();
        $project = $this->container['taskFinderModel']->getProjectId($taskId);
        $role = $this->container['projectRoleModel']->create($project, 'Assigned only');
        $this->container['projectRoleRestrictionModel']->create($project, $role, \Kanboard\Model\ProjectRoleRestrictionModel::RULE_TASK_UPDATE_ASSIGNED);
        $this->container['projectUserRoleModel']->removeUser($project, 1);
        $this->container['projectUserRoleModel']->addUser($project, 1, 'Assigned only');

        $this->setRunRequest('POST', [], ['dry_run' => '1']);
        (new SchedulerController($this->container))->run();
        $this->assertSame('Dry run: 0 task(s) would be rescheduled.', $this->container['flash']->getMessage('success'));
        $this->setRunRequest('POST', ['confirmed' => '1']);
        (new SchedulerController($this->container))->run();
        $this->assertSame($due, (int) $this->container['taskFinderModel']->getById($taskId)['date_due']);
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

    // Catches losing a form default, or a checkbox left out of the form no longer turning its setting off.
    public function testSaveKeepsTheFormsRules(): void
    {
        $config = $this->container['schedulerConfigModel'];
        $this->setRunRequest('POST', [
            'master' => '1', 'target_hour' => '99', 'working_days' => ' 1,2 ', 'holidays' => "2026-12-25\nnonsense\n",
            'declump' => '-4', 'badge_days' => '9', 'post_activity' => '1',
        ]);
        (new SchedulerController($this->container))->save();
        $this->assertSame([true, 23, [1, 2], ['2026-12-25'], 0, 9, false, true], [
            $config->isMasterEnabled(), $config->getTargetHour(), $config->getWorkingDays(), $config->getHolidays(),
            $config->getDeclumpThreshold(), $config->getBadgeDays(), $config->respectBlocks(), $config->postToActivity(),
        ]);

        $this->setRunRequest('POST');
        (new SchedulerController($this->container))->save();
        $this->assertSame([false, 2, [1, 2, 3, 4, 5], [], 0, 3, false, false], [
            $config->isMasterEnabled(), $config->getTargetHour(), $config->getWorkingDays(), $config->getHolidays(),
            $config->getDeclumpThreshold(), $config->getBadgeDays(), $config->respectBlocks(), $config->postToActivity(),
        ]);
    }

    // Catches a toggle rule that lets in anyone but this project's manager or an app admin.
    public function testToggleIsForTheProjectsManagerOrAnAdmin(): void
    {
        $project = (new ProjectModel($this->container))->create(['name' => 'P']);
        $other = (new ProjectModel($this->container))->create(['name' => 'Other']);
        $users = $this->container['userModel'];
        $roles = $this->container['projectUserRoleModel'];
        $may = [];
        foreach (['manager' => 'project-manager', 'member' => 'project-member', 'viewer' => 'project-viewer'] as $name => $role) {
            $roles->addUser($project, $ids[$name] = $users->create(['username' => $name]), $role);
        }
        $roles->addUser($other, $ids['foreign'] = $users->create(['username' => 'foreign']), 'project-manager');
        $ids['admin'] = 1;
        foreach ($ids as $name => $id) {
            $before = $this->container['schedulerConfigModel']->isProjectEnabled($project);
            $this->setRunRequest('GET', [], ['project_id' => (string) $project]);
            $this->container['userSession']->initialize($users->getById($id));
            $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST', 'SCRIPT_NAME' => '/index.php'],
                ['project_id' => (string) $project], ['csrf_token' => $this->container['token']->getCSRFToken()]);
            try {
                (new SchedulerController($this->container))->toggleProject();
            } catch (AccessForbiddenException) {
            }
            $may[$name] = $this->container['schedulerConfigModel']->isProjectEnabled($project) !== $before;
        }
        $this->assertSame(['manager' => true, 'member' => false, 'viewer' => false, 'foreign' => false, 'admin' => true], $may);

        $this->setRunRequest('POST', [], ['project_id' => '9999']);
        $this->expectException(AccessForbiddenException::class);
        (new SchedulerController($this->container))->toggleProject();
    }
}

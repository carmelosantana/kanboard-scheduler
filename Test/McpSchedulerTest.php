<?php

require_once 'tests/units/Base.php';

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\SchedulerPlugin\Model\SchedulerConfigModel;
use Kanboard\Plugin\SchedulerPlugin\Plugin;
use KanboardTests\units\Base;

class McpSchedulerTest extends Base
{
    private const ALL_DAYS = '1,2,3,4,5,6,7';

    private SchedulerConfigModel $config;
    private array $users = ['admin' => 1];
    private int $project;
    private int $other;
    private string $timezone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->timezone = date_default_timezone_get();
        require_once __DIR__.'/schema.php';
        scheduler_test_schema($this->container['db']->getConnection());
        foreach (['Config', 'Log'] as $name) {
            $class = '\Kanboard\Plugin\SchedulerPlugin\Model\Scheduler'.$name.'Model';
            $this->container['scheduler'.$name.'Model'] = fn ($c) => new $class($c);
        }
        $this->container['schedulerRunner'] = fn ($c) => new \Kanboard\Plugin\SchedulerPlugin\Model\SchedulerRunner($c);
        $this->config = $this->container['schedulerConfigModel'];

        $this->project = $this->container['projectModel']->create(['name' => 'P']);
        $this->other = $this->container['projectModel']->create(['name' => 'Other']);
        foreach ([
            'app_manager' => [Role::APP_MANAGER, null, null],
            'manager' => [Role::APP_USER, $this->project, Role::PROJECT_MANAGER],
            'member' => [Role::APP_USER, $this->project, Role::PROJECT_MEMBER],
            'viewer' => [Role::APP_USER, $this->project, Role::PROJECT_VIEWER],
            'foreign_manager' => [Role::APP_USER, $this->other, Role::PROJECT_MANAGER],
        ] as $name => [$role, $project, $projectRole]) {
            $this->users[$name] = $this->container['userModel']->create(['username' => $name, 'role' => $role]);
            if ($project !== null) {
                $this->container['projectUserRoleModel']->addUser($project, $this->users[$name], $projectRole);
            }
        }
        $this->signIn('admin');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        parent::tearDown();
    }

    private function signIn(string $name): void
    {
        if ($name === 'signed_out') {
            session_set('user', []);
            return;
        }
        $this->container['userSession']->initialize($this->container['userModel']->getById($this->users[$name]));
    }

    private function call(string $handler, array $args = []): array
    {
        return (new Plugin($this->container))->getMcpHandlers()[$handler]($args);
    }

    /** The message when the call is refused as bad input; fails on any other outcome. */
    private function refusal(string $handler, array $args = []): string
    {
        try {
            $this->call($handler, $args);
        } catch (\InvalidArgumentException $error) {
            return $error->getMessage();
        }
        $this->fail("$handler was not refused");
    }

    private function isDenied(string $handler, array $args = []): bool
    {
        try {
            $this->call($handler, $args);
            return false;
        } catch (AccessDeniedException) {
            return true;
        }
    }

    private function switchOn(int ...$projects): void
    {
        $this->config->saveSettings([SchedulerConfigModel::MASTER => true, SchedulerConfigModel::WORKING_DAYS => self::ALL_DAYS]);
        foreach ($projects as $project) {
            $this->config->setProjectEnabled($project, true);
        }
    }

    private function overdue(int $project, string $due = '5 days ago 17:30'): int
    {
        return $this->container['taskCreationModel']->create(['project_id' => $project, 'title' => 'Overdue', 'date_due' => strtotime($due), 'creator_id' => 1]);
    }

    private function due(int $task): int
    {
        return (int) $this->container['taskFinderModel']->getById($task)['date_due'];
    }

    /** Every row a sweep could write. */
    private function snapshot(): array
    {
        $rows = [];
        foreach (['tasks', 'scheduler_runs', 'scheduler_moves', 'task_has_metadata', 'project_has_metadata', 'project_activities', 'settings'] as $table) {
            $rows[$table] = $this->container['db']->table($table)->findAll();
        }
        return $rows;
    }

    // Catches a missing or weaker admin check on any action, and a check made after the work.
    public function testAdminActionsAreDeniedToEveryoneElse(): void
    {
        $this->switchOn($this->project);
        $this->overdue($this->project);
        $run = $this->container['schedulerLogModel']->createRun('cli', false);
        $before = $this->snapshot();
        foreach (['app_manager', 'manager', 'member', 'viewer', 'foreign_manager', 'signed_out'] as $name) {
            $this->signIn($name);
            foreach ([
                'readSettings' => [], 'previewSweep' => ['project_id' => $this->project], 'listRuns' => [],
                'listRunMoves' => ['run_id' => $run], 'updateSettings' => ['badge_days' => 9], 'runSweep' => ['project_id' => $this->project],
            ] as $handler => $args) {
                $this->assertTrue($this->isDenied($handler, $args), "$name $handler");
            }
        }
        $this->assertSame($before, $this->snapshot());
    }

    // Catches a rule looser or stricter than the web toggle, a trusted project id, and a flip in place of a set.
    public function testSetEnabledFollowsTheWebToggle(): void
    {
        foreach (['member', 'viewer', 'foreign_manager', 'app_manager', 'signed_out'] as $name) {
            $this->signIn($name);
            $this->assertTrue($this->isDenied('setProjectEnabled', ['project_id' => $this->project, 'enabled' => true]), $name);
        }
        $this->assertFalse($this->config->isProjectEnabled($this->project));

        foreach (['manager', 'admin'] as $name) {
            $this->signIn($name);
            foreach ([true, true, false, false] as $enabled) {
                $this->assertSame(
                    ['project_id' => $this->project, 'enabled' => $enabled, 'master_enabled' => false],
                    $this->call('setProjectEnabled', ['project_id' => $this->project, 'enabled' => $enabled])
                );
                $this->assertSame($enabled, $this->config->isProjectEnabled($this->project));
            }
            $this->assertTrue($this->isDenied('setProjectEnabled', ['project_id' => 99999, 'enabled' => true]));
        }
        $this->switchOn();
        $this->assertTrue($this->call('setProjectEnabled', ['project_id' => $this->project, 'enabled' => true])['master_enabled']);
    }

    // Catches a preview that writes, or that plans something other than the run after it.
    public function testPreviewWritesNothingAndMatchesTheRun(): void
    {
        $this->switchOn($this->project, $this->other);
        $task = $this->overdue($this->project);
        $second = $this->overdue($this->project, '3 days ago 09:00');
        $elsewhere = $this->overdue($this->other);
        $due = $this->due($elsewhere);

        $before = $this->snapshot();
        $preview = $this->call('previewSweep', ['project_id' => $this->project]);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame([2, false, null], [$preview['would_move'], $preview['truncated'], $preview['not_run_because']]);
        $this->assertSame([
            'task_id' => $task, 'project_id' => $this->project,
            'old_due' => date('c', strtotime('5 days ago 17:30')), 'new_due' => date('c', strtotime('today 17:30')), 'reason' => 'roll-forward',
        ], $preview['moves'][0]);

        $one = $this->call('previewSweep', ['project_id' => $this->project, 'limit' => 1]);
        $this->assertSame([2, 1, true], [$one['would_move'], count($one['moves']), $one['truncated']]);

        $run = $this->call('runSweep', ['project_id' => $this->project]);
        $this->assertSame([2, $preview['moves'], false], [$run['moved'], $run['moves'], $run['truncated']]);
        $this->assertSame([strtotime('today 17:30'), strtotime('today 09:00'), $due], [$this->due($task), $this->due($second), $this->due($elsewhere)]);
        $this->assertSame('mcp', $this->container['db']->table('scheduler_runs')->eq('id', $run['run_id'])->findOneColumn('trigger'));
        $this->assertSame($preview['moves'], $this->call('listRunMoves', ['run_id' => $run['run_id']])['moves']);
    }

    // Catches an empty result that reads as "nothing is overdue", and a run that reports success without running.
    public function testEachReasonForNotRunningIsNamed(): void
    {
        $task = $this->overdue($this->project);
        $due = $this->due($task);
        $refused = function (string $reason, string $message) use ($task, $due): void {
            $preview = $this->call('previewSweep', ['project_id' => $this->project]);
            $this->assertSame([0, [], $reason], [$preview['would_move'], $preview['moves'], $preview['not_run_because']]);
            $this->assertStringContainsString($message, $this->refusal('runSweep', ['project_id' => $this->project]));
            $this->assertSame($due, $this->due($task));
        };
        $this->config->setProjectEnabled($this->project, true);
        $refused('master_off', 'Settings > Scheduler');
        $this->switchOn();
        $this->config->setProjectEnabled($this->project, false);
        $refused('project_off', 'scheduler_project');
        $this->config->setProjectEnabled($this->project, true);
        $this->container['projectModel']->disable($this->project);
        $refused('project_closed', 'closed');

        $this->assertSame('No project has this id.', $this->refusal('previewSweep', ['project_id' => 99999]));
        $this->assertSame('No project has this id.', $this->refusal('runSweep', ['project_id' => 99999]));
        $this->assertSame(0, $this->container['db']->table('scheduler_runs')->count());
    }

    // Catches a missing cap, an off-by-one at 500, and a cap checked after the first writes.
    public function testRunIsRefusedAboveFiveHundredMoves(): void
    {
        $this->switchOn($this->project);
        $row = $this->container['db']->table('tasks')->eq('id', $this->overdue($this->project))->findOne();
        $this->container['db']->startTransaction();
        for ($i = 1; $i <= 500; $i++) {
            $this->container['db']->table('tasks')->insert(['id' => $row['id'] + $i] + $row);
        }
        $this->container['db']->closeTransaction();

        $before = $this->snapshot();
        $message = $this->refusal('runSweep', ['project_id' => $this->project]);
        $this->assertStringContainsString('501 tasks', $message);
        $this->assertStringContainsString('./cli scheduler:run --project='.$this->project, $message);
        $this->assertSame($before, $this->snapshot());
        $this->assertCount(200, $this->call('previewSweep', ['project_id' => $this->project, 'limit' => 200])['moves']);

        $this->container['db']->table('tasks')->eq('id', $row['id'])->remove();
        $started = microtime(true);
        $run = $this->call('runSweep', ['project_id' => $this->project]);
        $this->assertLessThan(30, microtime(true) - $started, 'the largest sweep must end well inside one request');
        $this->assertSame([500, 50, true], [$run['moved'], count($run['moves']), $run['truncated']]);

        $page = $this->call('listRunMoves', ['run_id' => $run['run_id']]);
        $this->assertSame([50, 50], [count($page['moves']), $page['next_offset']]);
        $page = $this->call('listRunMoves', ['run_id' => $run['run_id'], 'limit' => 200, 'offset' => 300]);
        $this->assertSame([200, null], [count($page['moves']), $page['next_offset']]);
    }

    // Catches a wrong page boundary, an unfinished sweep shown as done, and an unknown run read as an empty one.
    public function testRunsPageAndShowUnfinishedSweeps(): void
    {
        $log = $this->container['schedulerLogModel'];
        for ($i = 0; $i < 51; $i++) {
            $log->finishRun($log->createRun('cli', false), $i);
        }
        $stopped = $log->createRun('web', false);

        $page = $this->call('listRuns');
        $this->assertSame([50, 50], [count($page['runs']), $page['next_offset']]);
        $this->assertSame([$stopped, null, false, 'web', null], array_values(array_diff_key($page['runs'][0], ['started_at' => 1])));
        $this->assertSame([true, 'cli', 50], [$page['runs'][1]['finished'], $page['runs'][1]['trigger'], $page['runs'][1]['moved']]);
        $page = $this->call('listRuns', ['offset' => 50]);
        $this->assertSame([2, null], [count($page['runs']), $page['next_offset']]);

        $this->assertSame(['run_id' => $stopped, 'moves' => [], 'next_offset' => null], $this->call('listRunMoves', ['run_id' => $stopped]));
        $this->assertSame('No sweep has this run_id.', $this->refusal('listRunMoves', ['run_id' => $stopped + 1]));
    }

    // Catches an update that resets what it was not given, returns stale values, or reaches the master switch.
    public function testUpdateChangesOneSettingAndReturnsTheNewValues(): void
    {
        $this->assertSame([
            'enabled' => false, 'target_hour' => 2, 'working_days' => [1, 2, 3, 4, 5], 'holidays' => [], 'holidays_truncated' => false,
            'max_tasks_per_day' => 0, 'skip_blocked' => true, 'post_activity' => true, 'badge_days' => 3, 'last_run' => null, 'projects_on' => 0,
        ], $before = $this->call('readSettings'));

        $new = [
            'target_hour' => 6, 'working_days' => [1, 3], 'holidays' => ['2026-12-25', '2027-01-01'],
            'max_tasks_per_day' => 4, 'skip_blocked' => false, 'post_activity' => false, 'badge_days' => 0,
        ];
        foreach ($new as $name => $value) {
            $before[$name] = $value;
            $this->assertSame($before, $this->call('updateSettings', [$name => $value, 'master' => true]), $name);
        }
        $this->assertSame($before, $this->call('readSettings'));
        $this->assertSame([], $this->call('updateSettings', ['holidays' => []])['holidays']);

        $saved = $this->snapshot()['settings'];
        $this->assertStringContainsString('at least one', $this->refusal('updateSettings', ['master' => true]));
        $this->assertSame($saved, $this->snapshot()['settings']);
        $this->assertFalse($this->config->isMasterEnabled());

        $this->switchOn($this->project);
        $this->config->setLastRun('2026-12-18');
        $now = $this->call('readSettings');
        $this->assertSame([true, '2026-12-18', 1], [$now['enabled'], $now['last_run'], $now['projects_on']]);
    }

    // Catches silently dropping a bad value as the form does, and saving the good half of a bad call.
    public function testUpdateRefusesBadValuesAndSavesNothing(): void
    {
        $before = $this->snapshot()['settings'];
        foreach ([
            ['working_days' => []], ['working_days' => [0]], ['working_days' => [1, 8]],
            ['holidays' => ['2026-02-31']], ['holidays' => ['25/12/2026']], ['holidays' => ["2026-12-25\n"]], ['holidays' => ['2026-12-25', '']],
            ['target_hour' => 24], ['target_hour' => -1], ['max_tasks_per_day' => -1], ['max_tasks_per_day' => 1001], ['badge_days' => 366],
        ] as $bad) {
            $this->assertStringContainsString(array_key_first($bad), $this->refusal('updateSettings', ['post_activity' => false] + $bad));
            $this->assertSame($before, $this->snapshot()['settings']);
        }
    }

    // Catches an unbounded list when the web form stored a long one.
    public function testSettingsBoundTheHolidays(): void
    {
        $days = array_map(fn ($i) => date('Y-m-d', 86400 * $i), range(1, 201));
        $this->config->saveSettings([SchedulerConfigModel::HOLIDAYS => implode("\n", $days)]);
        $settings = $this->call('readSettings');
        $this->assertSame([200, true], [count($settings['holidays']), $settings['holidays_truncated']]);
    }

    // Catches planning in the server's timezone instead of the caller's.
    public function testDaysFollowTheCallersTimezone(): void
    {
        $this->switchOn($this->project);
        // One of these two zones is always a day ahead of the other.
        foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $zone) {
            $this->container['userModel']->update(['id' => 1, 'timezone' => $zone]);
            $this->signIn('admin');
            date_default_timezone_set('UTC');
            $local = new \DateTimeImmutable('now', new \DateTimeZone($zone));
            $this->container['db']->table('tasks')->remove();
            $this->overdue($this->project, $local->modify('-4 days')->setTime(22, 0)->format('c'));

            $move = $this->call('previewSweep', ['project_id' => $this->project])['moves'][0];
            $this->assertSame($local->setTime(22, 0)->format('c'), $move['new_due']);
        }
    }

    /** Gives someone a custom role that may update only the tasks assigned to them. */
    private function limitToAssignedTasks(string $name): void
    {
        $role = $this->container['projectRoleModel']->create($this->project, 'Assigned only '.$name);
        $this->container['projectRoleRestrictionModel']->create($this->project, $role, \Kanboard\Model\ProjectRoleRestrictionModel::RULE_TASK_UPDATE_ASSIGNED);
        $this->container['projectUserRoleModel']->removeUser($this->project, $this->users[$name]);
        $this->container['projectUserRoleModel']->addUser($this->project, $this->users[$name], 'Assigned only '.$name);
    }

    // Catches a sweep that moves tasks its starter could not edit by hand, and a preview that promises them.
    public function testACustomRoleLimitsTheSweepToAssignedTasks(): void
    {
        $this->switchOn($this->project);
        $assigned = $this->overdue($this->project);
        $this->container['db']->table('tasks')->eq('id', $assigned)->update(['owner_id' => $this->users['admin']]);
        $foreign = $this->overdue($this->project);
        $due = $this->due($foreign);

        $this->limitToAssignedTasks('member');
        $this->signIn('member');
        $this->assertTrue($this->isDenied('runSweep', ['project_id' => $this->project]));
        $this->assertSame([$due, $due], [$this->due($assigned), $this->due($foreign)]);

        $this->limitToAssignedTasks('admin');
        $this->signIn('admin');
        $this->assertSame([$assigned], array_column($this->call('previewSweep', ['project_id' => $this->project])['moves'], 'task_id'));
        $this->assertSame([$assigned], array_column($this->call('runSweep', ['project_id' => $this->project])['moves'], 'task_id'));
        $this->assertSame($due, $this->due($foreign));

        // The daily sweep and the CLI act for the project, not for a person.
        $this->assertSame(1, $this->container['schedulerRunner']->run(['project_id' => $this->project])['total_moved']);
    }
}

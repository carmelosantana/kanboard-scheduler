<?php

namespace Kanboard\Plugin\SchedulerPlugin\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/**
 * The tools in mcp-tools.json. McpServer signs the caller in; every handler still checks who they are.
 * The master switch is left to a person: turning it on can start a sweep of every opted-in project.
 */
class McpScheduler extends Base
{
    const DEFAULT_LIMIT = 50;
    const MAX_LIMIT = 200;
    const MAX_MOVES = 500;
    const MAX_HOLIDAYS = 200;

    const SETTINGS = array(
        'target_hour'       => SchedulerConfigModel::TARGET_HOUR,
        'working_days'      => SchedulerConfigModel::WORKING_DAYS,
        'holidays'          => SchedulerConfigModel::HOLIDAYS,
        'max_tasks_per_day' => SchedulerConfigModel::DECLUMP,
        'skip_blocked'      => SchedulerConfigModel::RESPECT_BLOCKS,
        'post_activity'     => SchedulerConfigModel::POST_ACTIVITY,
        'badge_days'        => SchedulerConfigModel::BADGE_DAYS,
    );
    const HIGHEST = array('target_hour' => 23, 'max_tasks_per_day' => 1000, 'badge_days' => 365);

    public function readSettings(): array
    {
        $this->requireAdmin();

        return $this->settings();
    }

    public function updateSettings(array $args): array
    {
        $this->requireAdmin();
        $changes = array();
        foreach (array_intersect_key($args, self::SETTINGS) as $name => $value) {
            $changes[self::SETTINGS[$name]] = $this->checked($name, $value);
        }
        if (empty($changes)) {
            throw new InvalidArgumentException('Give at least one setting to change.');
        }
        if (! $this->schedulerConfigModel->saveSettings($changes)) {
            throw new \RuntimeException('Scheduler settings were not saved');
        }

        return $this->settings();
    }

    public function previewSweep(array $args): array
    {
        $this->requireAdmin();
        $projectId = $this->existingProject($args);
        $moves = $this->plannedMoves($projectId);
        $limit = $this->limit($args);

        return array(
            'project_id'      => $projectId,
            'would_move'      => count($moves),
            'moves'           => array_slice($moves, 0, $limit),
            'truncated'       => count($moves) > $limit,
            'not_run_because' => $this->schedulerRunner->notRunBecause($projectId),
        );
    }

    public function runSweep(array $args): array
    {
        $this->requireAdmin();
        $projectId = $this->existingProject($args);
        $reason = match ($this->schedulerRunner->notRunBecause($projectId)) {
            null => null,
            'master_off' => 'The scheduler is off. A person turns it on in Settings > Scheduler.',
            'project_off' => 'Automatic rescheduling is off for this project. Turn it on with scheduler_project.',
            'project_closed' => 'This project is closed.',
        };
        if ($reason !== null) {
            throw new InvalidArgumentException($reason);
        }
        // One request, several statements per task: a larger sweep could outlast the client.
        $planned = count($this->plannedMoves($projectId));
        if ($planned > self::MAX_MOVES) {
            throw new InvalidArgumentException(sprintf(
                'This would move %d tasks; the limit here is %d. On the server, run ./cli scheduler:run --project=%d',
                $planned, self::MAX_MOVES, $projectId
            ));
        }

        $result = $this->schedulerRunner->run(array('project_id' => $projectId, 'trigger' => 'mcp', 'as_person' => true));
        $moves = $this->movesOf($result, $projectId);

        return array(
            'project_id' => $projectId,
            'run_id'     => $result['run_id'],
            'moved'      => count($moves),
            'moves'      => array_slice($moves, 0, self::DEFAULT_LIMIT),
            'truncated'  => count($moves) > self::DEFAULT_LIMIT,
        );
    }

    public function listRuns(array $args): array
    {
        $this->requireAdmin();
        $limit = $this->limit($args);
        $offset = $this->offset($args);
        $rows = $this->schedulerLogModel->getRecentRuns($limit + 1, $offset);

        return array(
            'runs' => array_map(function (array $run) {
                $finished = (int) $run['finished_at'] > 0;
                return array(
                    'run_id'      => (int) $run['id'],
                    'started_at'  => date('c', (int) $run['started_at']),
                    'finished_at' => $finished ? date('c', (int) $run['finished_at']) : null,
                    'finished'    => $finished,
                    'trigger'     => $run['trigger'],
                    // The count is written at the end, so a sweep that stopped part-way has none. Its moves are in the log.
                    'moved'       => $finished ? (int) $run['moved_count'] : null,
                );
            }, array_slice($rows, 0, $limit)),
            'next_offset' => count($rows) > $limit ? $offset + $limit : null,
        );
    }

    public function listRunMoves(array $args): array
    {
        $this->requireAdmin();
        $runId = (int) $args['run_id'];
        if (! $this->schedulerLogModel->runExists($runId)) {
            throw new InvalidArgumentException('No sweep has this run_id.');
        }
        $limit = $this->limit($args);
        $offset = $this->offset($args);
        $rows = $this->schedulerLogModel->getMovesForRun($runId, $limit + 1, $offset);

        return array(
            'run_id'      => $runId,
            'moves'       => array_map(fn (array $row) => $this->move($row, (int) $row['project_id']), array_slice($rows, 0, $limit)),
            'next_offset' => count($rows) > $limit ? $offset + $limit : null,
        );
    }

    public function setProjectEnabled(array $args): array
    {
        $projectId = (int) $args['project_id'];
        if (! $this->schedulerConfigModel->mayToggle($projectId)) {
            throw new AccessDeniedException();
        }
        $this->schedulerConfigModel->setProjectEnabled($projectId, $args['enabled'] === true);

        return array(
            'project_id'     => $projectId,
            'enabled'        => $this->schedulerConfigModel->isProjectEnabled($projectId),
            'master_enabled' => $this->schedulerConfigModel->isMasterEnabled(),
        );
    }

    /** The settings page's rule. Days and times below follow the caller's timezone, as they do on the web. */
    private function requireAdmin(): void
    {
        if (! $this->userSession->isAdmin()) {
            throw new AccessDeniedException();
        }
        $this->timezoneModel->setCurrentTimezone();
    }

    private function existingProject(array $args): int
    {
        $projectId = (int) $args['project_id'];
        if (empty($this->projectModel->getById($projectId))) {
            throw new InvalidArgumentException('No project has this id.');
        }

        return $projectId;
    }

    private function settings(): array
    {
        $config = $this->schedulerConfigModel;
        $holidays = $config->getHolidays();

        return array(
            'enabled'            => $config->isMasterEnabled(),
            'target_hour'        => $config->getTargetHour(),
            'working_days'       => $config->getWorkingDays(),
            'holidays'           => array_slice($holidays, 0, self::MAX_HOLIDAYS),
            'holidays_truncated' => count($holidays) > self::MAX_HOLIDAYS,
            'max_tasks_per_day'  => $config->getDeclumpThreshold(),
            'skip_blocked'       => $config->respectBlocks(),
            'post_activity'      => $config->postToActivity(),
            'badge_days'         => $config->getBadgeDays(),
            'last_run'           => $config->getLastRun() ?: null,
            'projects_on'        => count($config->enabledProjectIds()),
        );
    }

    /** The web form drops values it cannot use. A caller that cannot see the form is told instead. */
    private function checked(string $name, mixed $value): mixed
    {
        if ($name === 'working_days') {
            if (empty($value) || array_diff($value, range(1, 7))) {
                throw new InvalidArgumentException('working_days needs at least one day from 1 (Monday) to 7 (Sunday).');
            }
            return implode(',', $value);
        }
        if ($name === 'holidays') {
            foreach ($value as $day) {
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $part) !== 1 || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
                    throw new InvalidArgumentException('holidays must be real dates as YYYY-MM-DD.');
                }
            }
            return implode("\n", $value);
        }
        if (isset(self::HIGHEST[$name]) && ($value < 0 || $value > self::HIGHEST[$name])) {
            throw new InvalidArgumentException(sprintf('%s must be from 0 to %d.', $name, self::HIGHEST[$name]));
        }

        return $value;
    }

    private function plannedMoves(int $projectId): array
    {
        return $this->movesOf($this->schedulerRunner->run(array('project_id' => $projectId, 'dry_run' => true, 'as_person' => true)), $projectId);
    }

    private function movesOf(array $result, int $projectId): array
    {
        return array_map(fn (array $move) => $this->move($move, $projectId), $result['projects'][0]['moves'] ?? array());
    }

    private function move(array $move, int $projectId): array
    {
        return array(
            'task_id'    => (int) $move['task_id'],
            'project_id' => $projectId,
            'old_due'    => date('c', (int) $move['old_date']),
            'new_due'    => date('c', (int) $move['new_date']),
            'reason'     => $move['reason'],
        );
    }

    private function limit(array $args): int
    {
        return max(1, min(self::MAX_LIMIT, (int) ($args['limit'] ?? self::DEFAULT_LIMIT)));
    }

    private function offset(array $args): int
    {
        return max(0, (int) ($args['offset'] ?? 0));
    }
}

<?php

namespace Kanboard\Plugin\SchedulerPlugin;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\SchedulerPlugin\Console\SchedulerRunCommand;

class Plugin extends Base
{
    public function initialize()
    {
        $this->container['schedulerConfigModel'] = function ($c) {
            return new \Kanboard\Plugin\SchedulerPlugin\Model\SchedulerConfigModel($c);
        };
        $this->container['schedulerLogModel'] = function ($c) {
            return new \Kanboard\Plugin\SchedulerPlugin\Model\SchedulerLogModel($c);
        };
        $this->container['schedulerRunner'] = function ($c) {
            return new \Kanboard\Plugin\SchedulerPlugin\Model\SchedulerRunner($c);
        };
        $this->container['cli']->add(new SchedulerRunCommand($this->container));

        $container = $this->container;
        $this->hook->on('template:layout:top', array(
            'template' => 'SchedulerPlugin:layout/webcron',
            'callable' => function () use ($container) {
                // A failing sweep must never break the page render of whoever triggered it.
                try {
                    (new \Kanboard\Plugin\SchedulerPlugin\Trigger\WebCronTrigger($container))->maybeRun();
                } catch (\Throwable $exception) {
                    $container['logger']->error('SchedulerPlugin web-cron failed: '.$exception->getMessage());
                }
                return array();
            },
        ));

        // Admin settings routes.
        $this->route->addRoute('scheduler/settings', 'SchedulerController', 'settings', 'SchedulerPlugin');
        $this->route->addRoute('scheduler/save', 'SchedulerController', 'save', 'SchedulerPlugin');
        $this->route->addRoute('scheduler/run', 'SchedulerController', 'run', 'SchedulerPlugin');
        $this->route->addRoute('scheduler/run/confirm', 'SchedulerController', 'confirmRun', 'SchedulerPlugin');

        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
            $controller === 'SchedulerController' && $plugin === 'SchedulerPlugin' ? ['settings'] : []
        );

        // Admin log routes + per-project toggle route.
        $this->route->addRoute('scheduler/log', 'SchedulerController', 'log', 'SchedulerPlugin');
        $this->route->addRoute('scheduler/log/run', 'SchedulerController', 'runDetail', 'SchedulerPlugin');
        $this->route->addRoute('scheduler/project/toggle', 'SchedulerController', 'toggleProject', 'SchedulerPlugin');

        // Config sidebar link.
        $this->hook->on('template:config:sidebar', array('template' => 'SchedulerPlugin:config/sidebar'));

        // Per-project sidebar: enable/disable auto-reschedule toggle.
        $this->hook->on('template:project:sidebar', array(
            'template' => 'SchedulerPlugin:project/toggle',
            'callable' => function ($project) use ($container) {
                return array('enabled' => $container['schedulerConfigModel']->isProjectEnabled($project['id']));
            },
        ));

        // Activity-stream event: register the name and point its render at our template.
        $this->eventManager->register('scheduler.tasks.rescheduled', t('Automatically rescheduled tasks'));
        $this->template->setTemplateOverride('event/scheduler_tasks_rescheduled', 'SchedulerPlugin:event/tasks_rescheduled');

        // Sitewide CSS for the calendar badge, activity marker and project sidebar toggle.
        $this->hook->on('template:layout:css', array('template' => 'plugins/SchedulerPlugin/Assets/css/scheduler.css'));

        // CalendarPlugin's calendarEventDecorators extension point (soft dependency —
        // if CalendarPlugin isn't installed, nothing ever consumes this container key).
        // Append, don't overwrite, so other plugins' decorators (e.g. DependencyPlugin's)
        // still run. The closure captures $this so schedulerConfigModel resolves lazily.
        $this->container['calendarEventDecorators'] = array_merge(
            isset($this->container['calendarEventDecorators']) ? $this->container['calendarEventDecorators'] : array(),
            array(function (array $event, array $row) {
                $projectId = (int) (isset($row['project_id']) ? $row['project_id'] : 0);
                $recent = $this->schedulerConfigModel->recentlyMovedTaskIds($projectId);
                if (in_array((int) $event['id'], $recent, true)) {
                    if (! isset($event['extendedProps']['badges'])) {
                        $event['extendedProps']['badges'] = array();
                    }
                    $event['extendedProps']['badges'][] = array('text' => "\u{23F0}", 'cls' => 'sch-moved');
                }
                return $event;
            })
        );
    }

    /**
     * Called by McpServer when it is installed; see mcp-tools.json.
     */
    public function getMcpHandlers(): array
    {
        $tools = new \Kanboard\Plugin\SchedulerPlugin\Model\McpScheduler($this->container);
        return array(
            'readSettings'      => $tools->readSettings(...),
            'previewSweep'      => $tools->previewSweep(...),
            'listRuns'          => $tools->listRuns(...),
            'listRunMoves'      => $tools->listRunMoves(...),
            'updateSettings'    => $tools->updateSettings(...),
            'setProjectEnabled' => $tools->setProjectEnabled(...),
            'runSweep'          => $tools->runSweep(...),
        );
    }

    public function getPluginName()        { return 'SchedulerPlugin'; }
    public function getPluginAuthor()      { return 'Carmelo Santana'; }
    public function getPluginVersion()     { return '1.2.0'; }
    public function getPluginDescription() { return 'Automatically roll overdue tasks forward: per-project opt-in, working-days and de-clump policies, audit log, calendar badge.'; }
    public function getPluginHomepage()    { return 'https://github.com/carmelosantana/kanboard-scheduler'; }
    public function getPluginLicense()     { return 'MIT'; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
}

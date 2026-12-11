<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Plugin\SchedulerPlugin\Plugin;
use KanboardTests\units\Base;

class HarborTokensTest extends Base
{
    public function testTemplatesHaveNoStaticStyle(): void
    {
        $templates = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../Template'));
        foreach ($templates as $template) {
            if ($template->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($template->getPathname());
            $this->assertDoesNotMatchRegularExpression(
                '/\bstyle\s*=\s*["\'](?! --[\w-]+:\s*<\?=)/ix',
                $source,
                $template->getPathname()
            );
        }
    }

    public function testSitewideStylesheetIsIntentional(): void
    {
        $this->container['request'] = new Request($this->container, [], [
            'controller' => 'DashboardController',
            'action' => 'show',
        ]);
        $this->container['router']->dispatch();
        (new Plugin($this->container))->initialize();
        $path = 'plugins/SchedulerPlugin/Assets/css/scheduler.css';
        $this->assertStringContainsString($path, $this->container['helper']->hook->asset('css', 'template:layout:css'));

        // The stylesheet serves calendar badges, activity markers and the project sidebar toggle.
        $css = file_get_contents(__DIR__.'/../Assets/css/scheduler.css');
        $this->assertLessThanOrEqual(320, strlen($css));
        $css = preg_replace('~/\*.*?\*/~s', '', $css);
        preg_match_all('/(?:^|(?<=[{};]))\s*([^{};]+)\{/', $css, $rules);
        $this->assertNotEmpty($rules[1]);

        $allowed = ['.sch-moved', '.cal-ev .sch-moved', '.fc-daygrid-event .sch-moved',
            '.activity-title span[title]', '.sch-toggle', '& > button'];
        foreach ($rules[1] as $selectors) {
            foreach (explode(',', $selectors) as $selector) {
                $this->assertContains(trim($selector), $allowed);
            }
        }
    }
}

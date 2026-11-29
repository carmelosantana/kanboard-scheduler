<?php

require_once 'tests/units/Base.php';

use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\SchedulerPlugin\Controller\SchedulerController;
use Kanboard\Plugin\SchedulerPlugin\Model\SchedulerConfigModel;
use Kanboard\Plugin\SchedulerPlugin\Plugin;
use KanboardTests\units\Base;

class SettingsContractTest extends Base
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->container['route']->enable();
        (new Plugin($this->container))->initialize();
    }

    public function testSettingsRendersTheSettingsContract(): void
    {
        $this->route('/scheduler/settings');
        $this->container['configModel']->save([
            SchedulerConfigModel::MASTER => '1',
            SchedulerConfigModel::TARGET_HOUR => '4',
            SchedulerConfigModel::WORKING_DAYS => '1,3,5',
            SchedulerConfigModel::HOLIDAYS => "2026-12-25\n2027-01-01",
            SchedulerConfigModel::DECLUMP => '6',
            SchedulerConfigModel::BADGE_DAYS => '2',
            SchedulerConfigModel::RESPECT_BLOCKS => '1',
            SchedulerConfigModel::POST_ACTIVITY => '1',
            SchedulerConfigModel::LAST_RUN => date('Y-m-d'),
        ]);
        $html = $this->render('settings');
        $this->assertSettingsContract($html, 'split', '#config-section .sidebar-content');

        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $form = $document->querySelector('form[data-settings-form]');
        foreach ([
            ['Schedule', 'master', 'xs', '[data-slot="switch"][checked]'],
            ['Schedule', 'target_hour', 'xs', '[value="4"]'],
            ['Schedule', 'working_days', 'sm', '[value="1,3,5"]'],
            ['Schedule', 'holidays', 'full', ''],
            ['Schedule', 'declump', 'xs', '[value="6"]'],
            ['Schedule', 'badge_days', 'xs', '[value="2"]'],
            ['Options', 'respect_blocks', 'xs', '[data-slot="switch"][checked]'],
            ['Options', 'post_activity', 'xs', '[data-slot="switch"][checked]'],
        ] as [$section, $name, $width, $attributes]) {
            $control = $form->querySelector('[data-width="'.$width.'"] [data-part="control"] [name="'.$name.'"]'.$attributes);
            $this->assertNotNull($control, $name);
            $this->assertSame($section, trim($control->closest('section')->querySelector('h3')->textContent));
            $row = $control->closest('[data-slot="setting"]');
            $this->assertNotNull($row->querySelector('label[for="'.$control->id.'"]'));
            $this->assertSame($row->querySelector('[data-part="desc"]')->id, $control->getAttribute('aria-describedby'));
        }
        $holidays = $form->querySelector('[data-slot="list-editor"] textarea[name="holidays"]');
        $this->assertNotNull($holidays);
        $this->assertSame("2026-12-25\n2027-01-01", $holidays->textContent);
        $this->assertSame('days', trim($form->querySelector('[data-part="with-unit"]')->textContent));
        $this->assertNotNull($form->querySelector('[data-slot="save-bar"] button[data-action="discard"]'));

        $danger = $form->nextElementSibling;
        $this->assertTrue($danger->matches('section[data-slot="settings-section"][data-own-actions][data-tone="danger"]'));
        $this->assertNull($danger->nextElementSibling);
        $this->assertCount(1, $danger->querySelectorAll('form'));
        $preview = $danger->querySelector('form[method="post"]');
        $this->assertNotNull($preview);
        $this->assertSame(
            $this->container['helper']->url->to('SchedulerController', 'run', ['plugin' => 'SchedulerPlugin', 'dry_run' => '1']),
            $preview->getAttribute('action')
        );
        $this->assertNotNull($preview->querySelector('input[name="csrf_token"]'));
        $this->assertSame('Preview (dry run)', trim($preview->querySelector('button[type="submit"]')->textContent));
        $this->assertNotNull($danger->querySelector('a.js-modal-confirm[href$="/scheduler/run/confirm"]'));
    }

    public function testConfirmRunPostsToTheRunRoute(): void
    {
        $this->route('/scheduler/run/confirm');
        $this->assertSame('confirmRun', $this->container['router']->getAction());
        $document = \Dom\HTMLDocument::createFromString($this->render('confirmRun'), LIBXML_NOERROR);
        $form = $document->querySelector('form[method="post"][action$="/scheduler/run"]');
        $this->assertNotNull($form);
        $this->assertNotNull($form->querySelector('input[type="hidden"][name="confirmed"][value="1"]'));
        $this->assertNotNull($form->querySelector('input[name="csrf_token"]'));
    }

    public function testKitModulesRequestSettingsOnlyForTheSettingsController(): void
    {
        foreach ([
            ['/scheduler/settings', [], ['settings']],
            ['/scheduler/run/confirm', [], ['settings']],
            ['/', ['controller' => 'OtherController', 'plugin' => 'SchedulerPlugin'], []],
            ['/', ['controller' => 'DashboardController'], []],
            ['/', ['controller' => 'SchedulerController', 'plugin' => 'Other'], []],
        ] as [$path, $params, $expected]) {
            $this->route($path, $params);
            $router = $this->container['router'];
            $requested = [];
            $this->container['hook']->merge('kit:modules', $requested, [$router->getController(), $router->getPlugin()]);
            $this->assertSame($expected, $requested, $path.' '.http_build_query($params));
        }
    }

    private function route(string $path, array $params = []): void
    {
        $this->container['request'] = new Request($this->container, [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => $path,
            'SCRIPT_NAME' => '/index.php',
            'PHP_SELF' => '/index.php',
            'QUERY_STRING' => '',
        ], $params);
        $this->container['router']->dispatch();
    }

    private function render(string $action): string
    {
        $this->container['userSession']->initialize($this->container['userModel']->getByUsername('admin'));
        $response = $this->createMock(Response::class);
        $html = '';
        $response->expects($this->once())->method('html')->willReturnCallback(
            static function (string $body) use (&$html): void {
                $html = $body;
            }
        );
        $this->container['response'] = $response;
        (new SchedulerController($this->container))->$action();
        return $html;
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        $this->assertCount(1, $bars);
        $bar = $bars->item(0);
        $this->assertTrue($form->contains($bar));
        $this->assertTrue($bar->classList->contains('form-actions'));
        $submit = $bar->querySelector('button[type="submit"]');
        $this->assertNotNull($submit);
        $this->assertSame('Save', trim($submit->textContent));

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting ' . $id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}

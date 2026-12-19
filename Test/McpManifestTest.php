<?php

require_once 'tests/units/Base.php';

use Kanboard\Plugin\SchedulerPlugin\Plugin;
use KanboardTests\units\Base;

// The wave contract's rules for mcp-tools.json. McpServer drops the whole manifest on a structural mistake.
class McpManifestTest extends Base
{
    // How each action reads as plain words in its tool's description.
    private const WORDS = [
        'settings' => 'settings', 'preview' => 'preview', 'runs' => 'runs', 'run_moves' => 'moves',
        'update' => 'update', 'set_enabled' => 'on or off', 'run' => 'run',
    ];

    private function manifest(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../mcp-tools.json'), true, 32, JSON_THROW_ON_ERROR);
    }

    public function testVersionAndHandlersMatchThePlugin(): void
    {
        $manifest = $this->manifest();
        $plugin = new Plugin($this->container);
        $metadata = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true);
        $this->assertSame('SchedulerPlugin', $manifest['plugin']);
        $this->assertSame([$metadata['version'], $metadata['version']], [$plugin->getPluginVersion(), $manifest['version']]);
        $this->assertSame(['0.7.0'], array_column(array_filter($metadata['recommends'], fn ($r) => $r['plugin'] === 'McpServer'), 'min_version'));

        $declared = [];
        foreach ($manifest['tools'] as $tool) {
            array_push($declared, ...array_column($tool['actions'], 'handler'));
        }
        $handlers = $plugin->getMcpHandlers();
        $this->assertSame($declared, array_keys($handlers));
        $this->assertContainsOnlyInstancesOf(\Closure::class, $handlers);
    }

    public function testDescriptionsFitTheContract(): void
    {
        foreach ($this->manifest()['tools'] as $tool) {
            $this->assertMatchesRegularExpression('/^scheduler_[a-z_]{1,22}$/D', $tool['name']);
            $this->assertMatchesRegularExpression('/^[A-Z][A-Za-z -]{1,63}$/D', $tool['title']);

            $text = $tool['description'];
            $this->assertStringStartsWith('Scheduler: ', $text);
            $this->assertStringNotContainsString('—', $text);
            $this->assertGreaterThanOrEqual(200, strlen($text));
            $this->assertLessThanOrEqual(600, strlen($text));
            $sentences = preg_split('/(?<=\.)\s+/', $text);
            $this->assertGreaterThanOrEqual(2, count($sentences));
            $this->assertLessThanOrEqual(5, count($sentences));
            $this->assertLessThan(250, strlen($sentences[0]));

            $used = [];
            foreach ($tool['actions'] as $action) {
                $this->assertStringContainsString(self::WORDS[$action['name']], $text);
                array_push($used, ...$action['params']['required'], ...$action['params']['optional']);
            }
            $this->assertEqualsCanonicalizing(array_values(array_unique($used)), array_keys($tool['argumentSchemas']));
            foreach ($tool['argumentSchemas'] as $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''));
            }
            // McpServer adds "Used by …" to each argument; leave it plenty of room below 5,000 bytes.
            $this->assertLessThan(3500, strlen(json_encode($tool['argumentSchemas'])));
        }
    }

    // Catches opening a write to read-only tokens, the sweep losing its confirm, and admin tools on /mcp.
    public function testEachToolDeclaresItsEffectsAndAudience(): void
    {
        $tools = array_column($this->manifest()['tools'], null, 'name');
        $this->assertSame(['scheduler_sweeps'], array_keys(array_filter($tools, fn ($t) => $t['readTokens'] ?? false)));
        $this->assertSame(['scheduler_sweeps'], array_keys(array_filter($tools, fn ($t) => $t['annotations']['readOnlyHint'])));
        $this->assertSame(['scheduler_run' => 'project_id'], array_filter(array_map(fn ($t) => $t['confirm'] ?? null, $tools)));
        $this->assertTrue($tools['scheduler_run']['annotations']['destructiveHint']);
        $this->assertSame(['scheduler_project'], array_keys(array_filter($tools, fn ($t) => in_array('full', $t['profiles'], true))));
        $this->assertArrayNotHasKey('master', $tools['scheduler_settings']['argumentSchemas']);
    }
}

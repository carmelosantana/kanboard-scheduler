// The scheduler tools over real MCP. A person turns the master switch on in the web form. Started by mcp.sh.
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';

const seed = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);
const {project, other, large} = seed;

async function rpc(as, path, method, params = {}) {
    const res = await fetch(origin + path, {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(60000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + seed.tokens[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params}),
    });
    return res.status === 200 ? res.json() : {error: {message: 'HTTP ' + res.status}};
}
async function raw(as, name, args, path) {
    const {result, error} = await rpc(as, path, 'tools/call', {name, arguments: args});
    if (error) return {error: error.message};
    return result.isError ? {error: result.content[0].text} : JSON.parse(result.content[0].text);
}
async function call(as, name, args, path = '/mcp/admin') {
    const reply = await raw(as, name, args, path);
    assert.equal(reply.error, undefined, `${as} ${name} ${JSON.stringify(args)}: ${reply.error}`);
    return reply;
}
async function refused(as, name, args, pattern, path = '/mcp/admin') {
    assert.match((await raw(as, name, args, path)).error ?? 'not refused', pattern, `${as} ${name} ${JSON.stringify(args)}`);
}
const listed = async (as, path) => ((await rpc(as, path, 'tools/list')).result?.tools ?? []).filter(({name}) => name.startsWith('scheduler_'));

/** A signed-in web session, without a browser. */
async function signIn(username) {
    const jar = {};
    const go = async (query, body) => {
        const res = await fetch(origin + '/?' + new URLSearchParams(query), {
            redirect: 'manual', method: body ? 'POST' : 'GET', body: body && new URLSearchParams(body),
            headers: {Cookie: Object.entries(jar).map(pair => pair.join('=')).join('; ')},
        });
        for (const cookie of res.headers.getSetCookie()) {
            const [, key, value] = cookie.match(/^([^=]+)=([^;]*)/);
            jar[key] = value;
        }
        return {status: res.status, html: await res.text()};
    };
    const csrf = html => html.match(/name="csrf_token" value="([^"]+)"/)[1];
    const login = await go({controller: 'AuthController', action: 'login'});
    const res = await go({controller: 'AuthController', action: 'check'}, {csrf_token: csrf(login.html), username, password: seed.passwords[username]});
    assert.equal(res.status, 302, username + ' did not sign in');
    return {go, csrf};
}

// 1. Who sees what.
const names = async (as, path) => (await listed(as, path)).map(({name}) => name).sort();
assert.deepEqual(await names('bossRead', '/mcp/admin'), ['scheduler_sweeps']);
assert.deepEqual(await names('boss', '/mcp/admin'), ['scheduler_project', 'scheduler_run', 'scheduler_settings', 'scheduler_sweeps']);
assert.deepEqual(await names('manager', '/mcp'), ['scheduler_project']);
assert.deepEqual(await names('managerRead', '/mcp'), []);
for (const tool of await listed('boss', '/mcp/admin')) {
    const bytes = Buffer.byteLength(JSON.stringify(tool.inputSchema));
    assert.ok(bytes < 5000);
    assert.match(tool.annotations.title ?? tool.title, /^Scheduler /);
    if (tool.name === 'scheduler_run') assert.ok(tool.inputSchema.required.includes('confirm'));
    console.log('  ', tool.name, 'schema', bytes, 'bytes');
}
console.log('PASS tools/list: read-only admin, admin, manager and read-only manager each see their own tools');

// 2. Opt in as the project's manager.
for (const as of ['member', 'foreign']) {
    await refused(as, 'scheduler_project', {action: 'set_enabled', project_id: project, enabled: true}, /^Access denied$/, '/mcp');
}
await refused('manager', 'scheduler_project', {action: 'set_enabled', project_id: other, enabled: true}, /^Access denied$/, '/mcp');
await refused('manager', 'scheduler_project', {action: 'set_enabled', project_id: 99999, enabled: true}, /^Access denied$/, '/mcp');
assert.deepEqual(await call('manager', 'scheduler_project', {action: 'set_enabled', project_id: project, enabled: true}, '/mcp'), {project_id: project, enabled: true, master_enabled: false});
const preview = (as = 'bossRead', args = {}) => call(as, 'scheduler_sweeps', {action: 'preview', project_id: project, ...args});
assert.equal((await preview()).not_run_because, 'master_off');
const run = (project_id, confirm) => ({action: 'run', project_id, ...(confirm === undefined ? {} : {confirm: String(confirm)})});
await refused('boss', 'scheduler_run', run(project, project), /Settings > Scheduler/);
console.log('PASS set_enabled: the manager only, on their own project; preview says master_off and run is refused');

// 3. Change the rules, then a person turns the scheduler on in the web form.
const before = await call('bossRead', 'scheduler_sweeps', {action: 'settings'});
const after = await call('boss', 'scheduler_settings', {action: 'update', holidays: ['2030-12-25'], badge_days: 7});
assert.deepEqual(after, {...before, holidays: ['2030-12-25'], badge_days: 7});
await refused('boss', 'scheduler_settings', {action: 'update', holidays: ['2030-02-31']}, /real dates/);
await refused('boss', 'scheduler_settings', {action: 'update', working_days: [8]}, /working_days/);
await refused('boss', 'scheduler_settings', {action: 'update', target_hour: 24}, /target_hour/);
await refused('boss', 'scheduler_settings', {action: 'update', master: true}, /at least one/);
const web = await signIn('boss');
const form = (await web.go({controller: 'SchedulerController', action: 'settings', plugin: 'SchedulerPlugin'})).html;
assert.match(form, /2030-12-25/);
const saved = await web.go({controller: 'SchedulerController', action: 'save', plugin: 'SchedulerPlugin'}, {
    csrf_token: web.csrf(form), master: 1, target_hour: 2, working_days: '1,2,3,4,5,6,7', holidays: '2030-12-25', declump: 0, badge_days: 7, respect_blocks: 1, post_activity: 1,
});
assert.equal(saved.status, 302);
assert.deepEqual(await call('bossRead', 'scheduler_sweeps', {action: 'settings'}), {...after, enabled: true});
console.log('PASS update changes only what it is given; the web form shows it and turns the scheduler on');

// 4. Preview, then run with and without the right confirm.
const planned = await preview();
assert.deepEqual([planned.would_move, planned.not_run_because, planned.moves.map(m => m.task_id)], [2, null, seed.tasks]);
assert.deepEqual(planned.moves.map(m => [m.old_due.slice(11, 16), m.new_due.slice(11, 16)]), [['17:30', '17:30'], ['22:00', '22:00']]);
assert.match(planned.moves[0].new_due, /-0[45]:00$/);
await refused('boss', 'scheduler_run', run(project), /confirm/);
await refused('boss', 'scheduler_run', run(project, other), /confirm/);
assert.deepEqual(await preview(), planned);
const done = await call('boss', 'scheduler_run', run(project, project));
assert.deepEqual([done.moved, done.moves, done.truncated], [2, planned.moves, false]);
assert.equal((await preview()).would_move, 0);
assert.deepEqual((await call('bossRead', 'scheduler_sweeps', {action: 'run_moves', run_id: done.run_id})).moves, planned.moves);
assert.equal((await preview('bossRead', {project_id: other})).would_move, 1, 'the other project was swept too');
const [latest] = (await call('bossRead', 'scheduler_sweeps', {action: 'runs', limit: 1})).runs;
assert.deepEqual([latest.run_id, latest.trigger, latest.moved, latest.finished], [done.run_id, 'mcp', 2, true]);
const log = (await web.go({controller: 'SchedulerController', action: 'runDetail', plugin: 'SchedulerPlugin', run_id: done.run_id})).html;
for (const id of seed.tasks) assert.ok(log.includes('#' + id), 'the log page lists task ' + id);
console.log('PASS preview, refused confirms, run: 17:30 and 22:00 New York kept, one project only, the log page agrees');

// 5. Read-only tokens and people who are not admins.
await refused('bossRead', 'scheduler_run', run(other, other), /./);
await refused('bossRead', 'scheduler_settings', {action: 'update', badge_days: 1}, /./);
await refused('bossRead', 'scheduler_project', {action: 'set_enabled', project_id: other, enabled: false}, /./);
await refused('manager', 'scheduler_sweeps', {action: 'runs'}, /./);
await refused('manager', 'scheduler_run', run(project, project), /./);
await refused('manager', 'scheduler_run', run(project, project), /./, '/mcp');
assert.deepEqual([(await call('bossRead', 'scheduler_sweeps', {action: 'settings'})).badge_days, (await preview('bossRead', {project_id: other})).would_move], [7, 1]);
console.log('PASS a read-only token and a project manager changed nothing');

// 6. The cap, and how long 500 moves take.
await refused('boss', 'scheduler_run', run(large, large), /501 tasks.*--project=/);
const closed = await rpc('boss', '/mcp', 'tools/call', {name: 'close_task', arguments: {task_id: seed.large_first}});
assert.ok(closed.result && !closed.result.isError, JSON.stringify(closed));
const started = performance.now();
const most = await call('boss', 'scheduler_run', run(large, large));
const ms = Math.round(performance.now() - started);
assert.deepEqual([most.moved, most.moves.length, most.truncated], [500, 50, true]);
assert.ok(ms < 20000, '500 moves took ' + ms + ' ms');
console.log('PASS 501 moves refused, 500 moved in', ms, 'ms');

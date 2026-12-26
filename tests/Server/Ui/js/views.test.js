import assert from 'node:assert/strict';
import test from 'node:test';
import * as views from '../../../../server/assets/views.js';

const NOW = Date.parse('2026-12-05T12:00:00Z');

const client = (change = {}) => ({
  id: 1, name: 'attic-laptop', location: 'attic', state: 'online', restarting: false, paused: false, draining: false, updating: false,
  memory_paused: false, last_seen: '2026-12-05T11:59:57Z', agent_version: '0123456789', agent_label: 'v3 (0123456789)', on_target: true,
  settings: { max_workers: 8, projects: ['nemesis'], paused: false, mem_floor_pct: 12 },
  metrics: { cpu_pct: 87.5, mem_total_mb: 8192, mem_avail_mb: 2048, swap_used_mb: 0, php_rss_mb: 3072, mysql_rss_mb: 1024, workers: 6 },
  relative_speed: 1.6, held: 40, running: 6, spooled: 0, sparkline: [], last_event: null, last_warning: null, ...change,
});

const run = (change = {}) => ({
  id: 'nemesis/20261205-110000', project: 'nemesis', code: '0123456789', status: 'running', priority: 0, weight: 1, seeds: '1-2000', env: {},
  only: null, clients: null, offline_hours: null, origin: 'cli', note: null, created_at: '2026-12-05T11:00:00Z', started_at: '2026-12-05T11:00:10Z',
  finished_at: null, total: 2000, counts: { pass: 1000, fail: 7, error: 1, leased: 40, pending: 952, cancelled: 0 },
  by_client: [{ client: 'attic-laptop', pass: 1000, fail: 7 }], eta: '2026-12-05T13:22:40Z', clusters: [], ...change,
});

/** The text a reader sees, on one line. */
const text = (html) => String(html).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
const buttons = (html) => [...String(html).matchAll(/data-action="([^"]+)"/g)].map((m) => m[1]);

test('totals', () => {
  const totals = { games_today: 1234, active_runs: 1, clients_online: 2, clients: 3 };
  assert.equal(text(views.totals({ totals })), '1,234 games today 1 active run 2 of 3 clients online');
  assert.match(text(views.totals({ totals: { ...totals, active_runs: 2 } })), /2 active runs/);
});

test('the last sync says what it did and what went wrong', () => {
  assert.equal(text(views.lastSync(null, NOW)), 'Never synced');
  const sync = { at: '2026-12-05T11:59:00Z', clients: ['mac', 'attic-laptop'], export: { lines: 1, failure_files: 0, waiting: [], errors: {} } };
  assert.equal(text(views.lastSync(sync, NOW)), '1 min ago : 1 result exported, asked mac, attic-laptop');
  const bad = { ...sync, clients: [], export: { ...sync.export, lines: 0, waiting: ['robinson'], errors: { nemesis: 'disk full' } } };
  assert.equal(text(views.lastSync(bad, NOW)), '1 min ago : 0 results exported, no client online to ask Waiting for a missing repo: robinson nemesis: disk full');
});

test('going offline: wait, go, come back', () => {
  const a = { since: '2026-12-05T11:59:00Z', left: false, waiting: ['dell', 'msi'], pending: 40 };
  assert.equal(views.isReady(a), false);
  assert.equal(text(views.away(a)), 'Keep the Mac on and online. Still handing out games to dell, msi. I’m staying');
  const ready = { ...a, waiting: [], pending: 0 };
  assert.equal(views.isReady(ready), true);
  assert.equal(text(views.away(ready)), 'You can go offline now. The clients that are online have their games. I’m staying');
  assert.match(text(views.away({ ...ready, pending: 1560 })), /1,560 games stay here until you are back\./);
  assert.match(text(views.away({ ...a, left: true })), /^You were offline\..* I’m back$/);
  assert.equal(views.isReady({ ...a, left: true }), true);
  assert.doesNotMatch(views.goAwayQuestion({ totals: { active_runs: 1 } }).text, /no active run/);
  assert.match(views.goAwayQuestion({ totals: { active_runs: 0 } }).text, /^There is no active run/);
});

test('a client’s status: being gone comes before what it did last', () => {
  const of = (change) => views.clientStatus(client(change));
  assert.deepEqual(of({}), ['online']);
  assert.deepEqual(of({ paused: true, draining: true }), ['draining', 'paused']);
  assert.deepEqual(of({ memory_paused: true }), ['paused, low memory']);
  assert.deepEqual(of({ updating: true }), ['updating']);
  assert.deepEqual(of({ restarting: true, paused: true }), ['restarting', 'paused']);
  assert.deepEqual(of({ state: 'lagging', draining: true }), ['lagging']);
  assert.deepEqual(of({ state: 'lost', updating: true, paused: true }), ['lost', 'paused']);
  assert.deepEqual(of({ state: 'offline' }), ['offline']);
});

test('a client that is off says until when', () => {
  const off = client({ state: 'off', off_until: '2026-12-05T22:00:00Z', paused: true });
  assert.match(views.statusText(off, NOW), /^Off until .*\d\d:\d\d, paused$/);
  assert.match(text(views.client(off, null, NOW)), /Off until/);
  assert.equal(views.statusText(client(), NOW), 'Online');
});

test('every status has a marker', () => {
  for (const change of [{}, { updating: true }, { draining: true }, { memory_paused: true }, { paused: true }, { restarting: true },
    { state: 'lagging' }, { state: 'lost' }, { state: 'offline' }, { state: 'off' }]) {
    assert.doesNotMatch(String(views.meeple(views.clientStatus(client(change))[0])), /undefined/);
  }
});

test('memory parts add up to the whole', () => {
  const m = client().metrics;
  assert.deepEqual(views.memoryParts(m), { php: 3072, mysql: 1024, other: 2048, free: 2048, swap: 0 });
  assert.deepEqual(views.memoryParts({ ...m, mysql_rss_mb: null, swap_used_mb: 300 }), { php: 3072, mysql: 0, other: 3072, free: 2048, swap: 300 });
  // RSS counts shared pages once per process, so it can be more than what is used
  assert.deepEqual(views.memoryParts({ ...m, mem_avail_mb: 6192 }), { php: 2000, mysql: 0, other: 0, free: 6192, swap: 0 });
});

test('a client’s card', () => {
  const shown = text(views.client(client(), '0.1.0', NOW));
  for (const part of ['attic-laptop', 'attic nemesis', 'Online seen 3 s ago', 'Workers 6 of 8', 'Speed 1.6× average', 'CPU 88%',
    '6.0 of 8.0 GB used, 2.0 available', 'PHP 3.0 MySQL 1.0 other 2.0', '40 games held', 'Agent v3 (0123456789)']) {
    assert.ok(shown.includes(part), `"${part}" in "${shown}"`);
  }
  assert.doesNotMatch(shown, /swap|target/);
  assert.match(text(views.client(client({ relative_speed: null }), '0.1.0', NOW)), /Speed –/);
});

test('a client’s card, the unusual parts', () => {
  const c = client({
    on_target: false, spooled: 3, running: 0, sparkline: [{ minute: '2026-12-05T11:59:00Z', mem_avail_mb: 2000 }],
    settings: { max_workers: null, projects: ['*'], mem_floor_pct: 12 }, location: null,
    metrics: { ...client().metrics, cpu_pct: null, mysql_rss_mb: null, swap_used_mb: 512, workers: 0 },
    last_warning: { at: '2026-12-05T10:00:00Z', level: 'warn', kind: 'mem_low', text: 'Backing off' },
  });
  const shown = text(views.client(c, 'v4 (aaaaaaaaaa)', NOW));
  for (const part of ['All projects', 'Workers 0 auto', 'Speed idle', 'CPU …', 'MySQL not measured', 'swap 0.5', '3 results not uploaded yet',
    'Agent v3 (0123456789), target is v4 (aaaaaaaaaa)', '2 h ago : Backing off', 'Available memory, last 60 min']) {
    assert.ok(shown.includes(part), `"${part}" in "${shown}"`);
  }
  assert.match(text(views.client(client({ settings: { max_workers: 1, projects: [], mem_floor_pct: 12 } }), null, NOW)), /No projects allowed/);
});

test('a warning leaves the card after 24 hours', () => {
  const at = (iso) => text(views.client(client({ last_warning: { at: iso, level: 'warn', kind: 'client_lost', text: 'dell is lost' } }), null, NOW));
  assert.match(at(new Date(NOW - 24 * 3600 * 1000 + 1000).toISOString()), /dell is lost/);
  assert.doesNotMatch(at(new Date(NOW - 24 * 3600 * 1000).toISOString()), /dell is lost/);
});

test('a client that is gone shows no old numbers, and one that never called has none', () => {
  assert.doesNotMatch(text(views.client(client({ state: 'offline' }), null, NOW)), /CPU|Memory/);
  const fresh = text(views.client(client({ metrics: null, last_seen: null, agent_version: null }), null, NOW));
  assert.match(fresh, /never seen/);
  assert.match(fresh, /No agent version yet/);
});

test('a client on its own page has no link to itself, and its charts and log are below', () => {
  const c = client({
    sparkline: [{ minute: '2026-12-05T11:59:00Z', mem_avail_mb: 2000 }],
    last_warning: { at: '2026-12-05T10:00:00Z', level: 'warn', kind: 'mem_low', text: 'Backing off' },
  });
  const page = views.client(c, null, NOW, { isPage: true });
  assert.doesNotMatch(String(page), /<h3>|sparkline|Backing off/);
  assert.match(text(page), /Workers 6 of 8/);
});

test('a running run', () => {
  const r = run({ note: 'night', env: { BOT_BRANCH: '1' }, only: '5p', clients: ['mac'], priority: 5, offline_hours: 8 });
  const shown = text(views.run(r, NOW));
  for (const part of ['nemesis/20261205-110000', 'Running', '0123456789', 'night', '1,008 of 2,000 games played', '1,000 passed', '7 failed', '1 errors',
    '40 running', '952 pending', 'in 1 h 22 min', 'BOT_BRANCH=1, only /5p/, on mac, priority 5, 8 h offline', 'attic-laptop 1,007 7 failed']) {
    assert.ok(shown.includes(part), `"${part}" in "${shown}"`);
  }
  assert.doesNotMatch(shown, /cancelled/);
});

test('a run on its own page has no link to itself, and its clients are in a table there', () => {
  const page = views.run(run(), NOW, { isPage: true });
  assert.doesNotMatch(String(page), /<h3>|class="chips"/);
  assert.deepEqual(buttons(page), ['pause', 'stop', 'restart-on-current']);
});

test('a run’s buttons are the ones that work now', () => {
  const of = (change) => buttons(views.run(run(change), NOW));
  assert.deepEqual(of({ status: 'queued' }), ['pause', 'stop', 'restart-on-current']);
  assert.deepEqual(of({ status: 'running' }), ['pause', 'stop', 'restart-on-current']);
  assert.deepEqual(of({ status: 'paused' }), ['resume', 'stop', 'restart-on-current']);
  assert.deepEqual(of({ status: 'stopping' }), ['restart-on-current']);
  assert.deepEqual(of({ status: 'done' }), ['restart-on-current']);
  assert.deepEqual(of({ status: 'done', origin: 'import' }), []);
});

test('a run that ended, or hasn’t started', () => {
  const ended = text(views.run(run({ status: 'done', finished_at: '2026-12-05T11:30:10Z', eta: null, by_client: [{ client: null, pass: 3, fail: 0 }] }), NOW));
  assert.match(ended, /Ended .* after 30 min/);
  assert.match(ended, /imported 3/);
  assert.doesNotMatch(ended, /games\/min/);
  const stopped = text(views.run(run({ status: 'stopped', started_at: null, finished_at: '2026-12-05T11:30:10Z', eta: null }), NOW));
  assert.doesNotMatch(stopped, /after/);
  const queued = text(views.run(run({ status: 'queued', started_at: null, eta: null, by_client: [] }), NOW));
  assert.match(queued, /Created/);
  assert.doesNotMatch(queued, /games\/min/);
});

test('what the farm’s data says is text, never HTML', () => {
  const evil = '<img src=x onerror=alert(1)>"';
  const all = [
    views.run(run({ note: evil, code: evil, only: evil, env: { A: evil }, clusters: [{ id: 1, title: evil, status: 'new', count: 2 }] }), NOW),
    views.client(client({ name: evil, location: evil, last_warning: { at: '2026-12-05T10:00:00Z', level: 'error', kind: 'x', text: evil } }), null, NOW),
    views.clusters([{ id: 1, project: evil, title: evil, status: 'new', count: 1, new: 1, last_seen: '2026-12-05T10:00:00Z' }], NOW),
  ];
  for (const html of all) assert.doesNotMatch(String(html), /<img/);
});

test('empty lists say what to do', () => {
  const state = { clients: [], runs: [], projects: [], agent_target: null };
  assert.match(text(views.clients(state, NOW)), /botfarm-agent enroll/);
  assert.match(text(views.runs(state, NOW)), /farm project add <path>|farm project add &lt;path&gt;/);
  assert.match(text(views.runs({ ...state, projects: [{}] }, NOW)), /New run/);
  assert.match(text(views.clusters([], NOW)), /No clusters/);
});

test('lists have one item each', () => {
  const state = { clients: [client(), client({ id: 2 })], runs: [run()], agent_target: null, projects: [] };
  assert.equal(views.clients(state, NOW).length, 2);
  assert.equal(views.runs(state, NOW).length, 1);
});

test('new failures', () => {
  const list = [{ id: 7, project: 'nemesis', title: 'LogicException', status: 'new', count: 1200, new: 3, last_seen: '2026-12-05T11:00:00Z' }];
  assert.match(text(views.clusters(list, NOW)), /LogicException nemesis New 3 1,200 1 h ago/);
});

test('confirmations say what is lost', () => {
  const other = run({ id: 'nemesis/other', status: 'paused' });
  const all = [run(), other, run({ id: 'nemesis/old', status: 'done' }), run({ id: 'robinson/x', project: 'robinson' })];
  const active = views.activeIds(all, 'nemesis');
  assert.deepEqual(active, ['nemesis/20261205-110000', 'nemesis/other']);
  assert.match(views.confirmation('stop', run(), active).text, /^992 games won’t be played/);
  assert.match(views.confirmation('restart-on-current', run(), active).text, /active runs: nemesis\/20261205-110000, nemesis\/other\.$/);
  assert.match(views.confirmation('restart-on-current', run({ status: 'done' }), []).text, /No other run is stopped/);
  assert.equal(views.confirmation('pause', run(), active), null);
  assert.match(text(views.confirmDialog(views.confirmation('stop', run(), active))), /Cancel Stop run$/);
});

test('the new-run form', () => {
  const state = {
    projects: [{ name: 'nemesis', title: 'Nemesis: Retaliation', env_allowed: ['BOT_BRANCH'] }, { name: 'robinson', title: null, env_allowed: [] }],
    clients: [client()],
  };
  const form = String(views.newRunDialog(state));
  assert.match(form, /<option value="nemesis">Nemesis: Retaliation<\/option><option value="robinson">robinson<\/option>/);
  assert.match(form, /name="env\.BOT_BRANCH"/);
  assert.match(form, /name="clients" value="attic-laptop"/);
  assert.equal(String(views.envFields(state.projects[1])), '');
  assert.doesNotMatch(String(views.newRunDialog({ projects: [], clients: [] })), /name="env/);
});

test('the new-run request leaves out what is empty', () => {
  const form = new FormData();
  for (const [key, value] of Object.entries({ project: 'nemesis', seeds: ' new:100 ', priority: '0', only: '', note: ' ', offline_hours: '', 'env.BOT_BRANCH': '' })) {
    form.set(key, value);
  }
  assert.deepEqual(views.runRequest(form), { project: 'nemesis', seeds: 'new:100', priority: 0 });

  for (const [key, value] of Object.entries({ priority: '-5', only: '^5p', note: 'night', offline_hours: '7.5', 'env.BOT_BRANCH': '1' })) form.set(key, value);
  form.append('clients', 'mac');
  form.append('clients', 'attic-laptop');
  assert.deepEqual(views.runRequest(form), {
    project: 'nemesis', seeds: 'new:100', priority: -5, only: '^5p', note: 'night', offline_hours: 7.5, clients: ['mac', 'attic-laptop'], env: { BOT_BRANCH: '1' },
  });
});

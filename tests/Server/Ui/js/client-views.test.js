import assert from 'node:assert/strict';
import test from 'node:test';
import * as parts from '../../../../server/assets/client-views.js';

const NOW = Date.parse('2026-12-05T12:00:00Z');
const SETTINGS = { max_workers: null, projects: ['*'], paused: false, mem_floor_pct: 12, offline_buffer_min: 60, batch_size_override: null, auto_update: true, power_off: null, off_after_min: null, starts: null, starts_zone: 'UTC' };

const page = (change = {}, client = {}) => ({
  client: { id: 1, name: 'attic-laptop', state: 'online', on_target: true, settings: SETTINGS, metrics: { mem_total_mb: 8192, disk_free_mb: 40960 }, ...client },
  agent_target: null, agent_target_label: null, auto: { workers: 16, worker_budget_mb: 300 },
  projects: [{ name: 'nemesis', title: 'Nemesis: Retaliation' }, { name: 'robinson', title: null }],
  info: { enrolled_at: '2026-12-01T10:00:00Z', hostname: 'DESKTOP-1', os: 'linux', arch: 'x86_64', wsl: true, cpus: 8, threads: 16, mem_total_mb: 8192,
    php_version: '8.4.14', mysql_version: null, user: 'pavel' },
  running: [], events: [], commands: [], ...change,
});

const text = (html) => String(html).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
const has = (shown, ...wanted) => wanted.forEach((part) => assert.ok(shown.includes(part), `"${part}" in "${shown}"`));

test('running games', () => {
  const row = { job: 7, run: 'nemesis/20261205-110000', name: '5p coop, seed 7', pid: 4242, rss_mb: 143.5, started_at: '2026-12-05T11:59:20Z' };
  const shown = parts.running(page({ running: [row, { ...row, job: 9, run: null, name: null }] }), NOW);
  has(text(shown), '5p coop, seed 7 nemesis/20261205-110000 40 s ago 144 MB 4242', 'Job 9 Not on this server');
  assert.match(String(shown), /href="\/runs\/nemesis\/20261205-110000"/);
  assert.equal(text(parts.running(page(), NOW)), 'None right now.');
  assert.match(text(parts.running(page({}, { state: 'lost' }), NOW)), /attic-laptop is lost/);
});

test('the settings form shows what is set', () => {
  const inputs = (data) => [...String(parts.settings(data)).matchAll(/<input[^>]*>/g)].map((m) => m[0].replace(/\s+/g, ' '));
  const auto = inputs(page());
  assert.match(auto[0], /value="auto" checked/);
  assert.match(auto[2], /name="max_workers".*value="16"/);
  assert.match(auto[3], /value="\*" checked/);
  assert.match(auto[4], /value="nemesis" checked disabled/);
  has(text(parts.settings(page())), 'Automatic: 16 on this computer', '300 MB each', 'Nemesis: Retaliation', 'robinson');

  const fixed = inputs(page({}, { settings: { ...SETTINGS, max_workers: 0, projects: ['robinson'], paused: true, auto_update: false } }));
  assert.doesNotMatch(fixed[0], /checked/);
  assert.match(fixed[1], /value="fixed" checked/);
  assert.match(fixed[2], /value="0"/);
  assert.deepEqual(fixed.slice(3, 6).map((i) => / checked/.test(i)), [false, false, true]);
  assert.deepEqual(fixed.slice(-2).map((i) => / checked/.test(i)), [true, false]);
});

test('only what the form changed is sent', () => {
  const form = (change = {}) => {
    const data = new FormData();
    const fields = { workers: 'auto', max_workers: '16', projects: ['*'], mem_floor_pct: '12', offline_buffer_min: '60', auto_update: 'yes', ...change };
    for (const [key, value] of Object.entries(fields)) {
      for (const one of [value].flat()) if (one !== null) data.append(key, one);
    }
    return data;
  };
  assert.deepEqual(parts.settingsChange(form(), SETTINGS), {});
  assert.deepEqual(parts.settingsChange(form({ workers: 'fixed', max_workers: '4' }), SETTINGS), { max_workers: 4 });
  assert.deepEqual(parts.settingsChange(form(), { ...SETTINGS, max_workers: 4 }), { max_workers: null });
  assert.deepEqual(parts.settingsChange(form({ projects: [], paused: 'yes', auto_update: null, mem_floor_pct: '20', offline_buffer_min: '0' }), SETTINGS),
    { projects: [], mem_floor_pct: 20, offline_buffer_min: 0, paused: true, auto_update: false });
  assert.deepEqual(parts.settingsChange(form({ projects: ['a', 'b'] }), { ...SETTINGS, projects: ['b', 'a'] }), {}, 'the order means nothing');
});

test('saving says when the client follows', () => {
  assert.equal(parts.settingsSaved(page().client), 'Saved. attic-laptop follows within 5 seconds');
  assert.match(parts.settingsSaved(page({}, { state: 'offline' }).client), /is offline, and follows when it is back/);
});

test('command buttons, and the question before the costly ones', () => {
  const kinds = (data) => [...String(parts.buttons(data)).matchAll(/data-command="([^"]+)"/g)].map((m) => m[1]);
  const byHand = ['drain', 'undrain', 'flush_spool', 'collect_diagnostics', 'purge_workspace', 'restart_mysql', 'restart_agent'];
  assert.deepEqual(kinds(page()), byHand);
  const behind = page({ agent_target_label: 'v4 (aaaaaaaaaa)' }, { on_target: false });
  assert.deepEqual(kinds(behind), [...byHand, 'update_agent']);
  has(text(parts.buttons(behind)), 'Update agent to v4 (aaaaaaaaaa)');

  const { client } = page();
  assert.deepEqual([...byHand, 'update_agent'].filter((kind) => parts.commandQuestion(kind, client) !== null), ['purge_workspace', 'restart_mysql', 'restart_agent']);
  assert.equal(parts.commandQuestion('restart_mysql', client).title, 'Restart MySQL on attic-laptop?');
  assert.equal(parts.commandSent('drain', client), 'Drain: attic-laptop gets it within 5 seconds');
  assert.match(parts.commandSent('drain', { ...client, state: 'lost' }), /gets it when it is back/);
});

test('switching off until a time', () => {
  const ready = (settings = {}, client = {}) => {
    const data = page({}, { settings: { ...SETTINGS, ...settings }, held: 0, ...client });
    return { ...data, info: { ...data.info, power: 'ready' } };
  };
  assert.match(String(parts.powerForm(ready({ power_off: 'off' }))), /type="time"/);
  for (const data of [ready(), ready({ power_off: 'off' }, { state: 'off' }), page({}, { settings: { ...SETTINGS, power_off: 'off' } })]) {
    assert.equal(String(parts.powerForm(data)), '');
  }

  const now = new Date(2026, 11, 5, 21, 55).getTime();
  const at = (day, h, m) => new Date(2026, 11, day, h, m).toISOString().replace('.000Z', 'Z');
  assert.equal(parts.nextTime('22:30', now), at(5, 22, 30));
  assert.equal(parts.nextTime('22:05', now), at(5, 22, 5));
  assert.equal(parts.nextTime('21:57', now), at(5, 21, 57), 'soon is still today');
  assert.match(parts.powerRefusal(at(5, 21, 57), now), /^21:57 is less than 3 minutes away/);
  assert.equal(parts.powerRefusal(at(5, 21, 58), now), null);
  assert.equal(parts.nextTime('21:55', now), at(6, 21, 55), 'over: tomorrow');
  assert.equal(parts.nextTime('08:00', now), at(6, 8, 0));

  const off = parts.powerQuestion(ready({ power_off: 'off' }, { held: 3 }).client, at(5, 22, 30), now);
  assert.equal(off.title, 'Switch attic-laptop off for 35 min?');
  assert.match(off.text, /^Until today, 22:30\. It finishes the 3 games it holds first\. Then it switches off/);
  assert.match(parts.powerQuestion(ready({ power_off: 'sleep' }).client, at(5, 22, 30), now).text, /^Until today, 22:30\. Then it sleeps/);
  const next = parts.powerQuestion(ready({ power_off: 'off' }).client, at(6, 8, 0), now);
  assert.match(`${next.title} ${next.text}`, /off for 10 h 5 min\? Until tomorrow, .*08:00\./);
});

test('the settings offer a way to go off only where there is one', () => {
  const shown = (power, set = null) => {
    const data = page({}, { settings: { ...SETTINGS, power_off: set } });
    return String(parts.settings({ ...data, info: { ...data.info, power } }));
  };
  assert.match(shown('ready', 'sleep').replace(/\s+/g, ' '), /value="sleep" checked/);
  assert.match(shown('ready').replace(/\s+/g, ' '), /name="power_off" value="" checked/);
  assert.doesNotMatch(shown(undefined), /name="power_off"/);
  assert.match(shown(undefined), /installer hasn’t allowed it/);
  assert.match(shown('its clock is wrong', 'off'), /name="power_off"/, 'so it can be turned off');
  assert.match(shown('its clock is wrong'), /from here: its clock is wrong\./);

  const form = new FormData();
  for (const [key, value] of Object.entries({ workers: 'auto', projects: '*', mem_floor_pct: '12', offline_buffer_min: '60', auto_update: 'yes', power_off: 'off' })) form.set(key, value);
  assert.deepEqual(parts.settingsChange(form, SETTINGS), { power_off: 'off' });
  form.set('power_off', '');
  assert.deepEqual(parts.settingsChange(form, { ...SETTINGS, power_off: 'off' }), { power_off: null });
});

test('switching itself off: the form', () => {
  const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
  const shown = (change, power = 'ready') => {
    const data = page({}, { settings: { ...SETTINGS, ...change } });
    return String(parts.settings({ ...data, info: { ...data.info, power } })).replace(/\s+/g, ' ');
  };
  assert.match(shown({}), /name="auto_off" value="yes" >.*name="off_after_min"[^>]*value="15"/);
  assert.match(shown({ off_after_min: 30, starts: '08:00', starts_zone: 'Mars' }), /value="yes" checked.*value="30".*value="08:00".*these are in Mars/);
  assert.doesNotMatch(shown({ starts: '08:00', starts_zone: zone }), /these are in/);
  assert.doesNotMatch(shown({}, null), /auto_off/);

  const form = new FormData();
  for (const [key, value] of Object.entries({ workers: 'auto', projects: '*', mem_floor_pct: '12', offline_buffer_min: '60', auto_update: 'yes', power_off: '', off_after_min: '15', starts: '' })) form.set(key, value);
  assert.deepEqual(parts.settingsChange(form, SETTINGS), {}, 'the minutes mean nothing while it is unticked');
  form.set('auto_off', 'yes');
  form.set('starts', ' every 6 h ');
  assert.deepEqual(parts.settingsChange(form, { ...SETTINGS, starts_zone: 'Mars' }), { off_after_min: 15, starts: 'every 6 h', starts_zone: zone });
});

test('switching itself off: what happens next', () => {
  const note = (plan, client = {}) => text(parts.powerNote(page({ auto_off: plan }, client), NOW));
  assert.match(note({ off_at: '2026-12-05T12:15:00Z', next_start: '2026-12-05T22:00:00Z', stays_on: null }), /^Switches itself off at \d\d:15 if nothing comes, until .*\d\d:00\.$/);
  assert.equal(note({ off_at: null, next_start: null, stays_on: 'no start time is set' }), 'Stays on: no start time is set.');
  assert.equal(note(null), '');
  assert.equal(note({ off_at: null, next_start: null, stays_on: 'it is off' }, { state: 'off' }), '');
});

test('commands and their answers', () => {
  const command = { id: 1, kind: 'drain', created_at: '2026-12-05T11:00:00Z', sent_at: null, acked_at: null, outcome: null };
  const shown = text(parts.commands(page({ commands: [
    command, { ...command, sent_at: 'x' }, { ...command, outcome: 'done' }, { ...command, kind: 'from_the_future', outcome: 'failed: <why>' },
  ] }), NOW));
  has(shown, 'Waiting for its next heartbeat', 'Sent, no answer yet', 'Done', 'from_the_future', 'Failed: &lt;why&gt;');
  assert.match(text(parts.commands(page(), NOW)), /No command/);
});

test('events', () => {
  const event = { id: 1, at: '2026-12-05T11:00:00Z', level: 'warn', kind: 'mem_low', text: 'Backing off' };
  const shown = String(parts.events([event, { ...event, level: 'info', kind: 'diagnostics', text: 'free -m\n<x>' }, { ...event, level: 'error' }], 'info', NOW));
  has(text(shown), 'warning , mem_low Backing off', 'error , mem_low');
  assert.match(shown, /<pre>free -m\n&lt;x&gt;<\/pre>/);
  assert.doesNotMatch(shown, /The latest/);
  assert.match(text(parts.events([event], 'info', NOW, 1)), /The latest 1\./);
  assert.deepEqual(['info', 'warn', 'error'].map((level) => text(parts.events([], level, NOW))), ['No events yet.', 'No warnings or errors.', 'No errors.']);
});

test('the computer and its ssh command', () => {
  const shown = text(parts.computer(page(), NOW));
  has(shown, 'ssh pavel@attic-laptop', 'Linux in WSL, x86_64', '8 cores, 16 threads', '8.0 GB', 'Free disk 40.0 GB', 'Not found by the agent', 'Tue 1 Dec');
  assert.doesNotMatch(shown, /hasn’t said|Windows/);

  const host = page({}, { metrics: { disk_free_mb: 0, host: { mem_avail_mb: 3072, mem_total_mb: 16384 } } });
  has(text(parts.computer(host, NOW)), 'Windows memory 3.0 of 16.0 GB available');

  const old = text(parts.computer(page({ info: { enrolled_at: '2026-12-01T10:00:00Z' } }, { metrics: null }), NOW));
  has(old, 'ssh attic-laptop', 'hasn’t said which user', 'System Unknown', 'Memory Unknown');
  assert.doesNotMatch(old, /Free disk/);
});

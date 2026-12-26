import assert from 'node:assert/strict';
import test from 'node:test';
import * as views from '../../../../server/assets/run-views.js';

const NOW = Date.parse('2026-12-05T12:00:00Z');

const data = (change = {}) => ({
  run: {
    id: 'nemesis/20261205-110000', project: 'nemesis', code: '0123456789', seeds: '1-20', env: { BOT_BRANCH: '1' }, finished_at: null,
    counts: { pass: 9, fail: 1, error: 0, leased: 0, pending: 0, cancelled: 0 },
  },
  clients: [{ client: 'mac', pass: 1200, fail: 3, errors: 2, mean_ms: 23411, peak_rss_mb: 150.5 }],
  tallies: { keys: ['round', 'end'], seeds: '1-10', groups: [
    { label: null, games: 10, failed: 1, counts: [[['2', 4], ['?', 6]], [['allDead', 10]]] },
    { label: 'Branches', games: 2, failed: 0, counts: [[['2', 2]], [['allDead', 2]]] },
  ] },
  failures: [], errors: { total: 0, latest: [] }, durations: null, command: 'bin/farm run nemesis --seeds 1-20', ...change,
});

const text = (html) => String(html).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();

test('clients', () => {
  assert.match(text(views.clients(data())), /mac 1,203 3 2 100% 23\.4 s 151 MB$/);
  const two = data({ clients: [{ ...data().clients[0], pass: 3, fail: 0 }, { ...data().clients[0], client: 'msi', pass: 1, fail: 0 }] });
  assert.match(text(views.clients(two)), /mac 3 0 2 75% .* msi 1 0 2 25%/);
  const imported = data({ clients: [{ client: null, pass: 5, fail: 0, errors: 0, mean_ms: null, peak_rss_mb: null }] });
  imported.run.finished_at = '2026-12-05T11:30:00Z';
  assert.match(text(views.clients(imported)), /imported 5 0 0 100% – –$/);
  assert.match(text(views.clients(data({ clients: [] }))), /^No client/);
});

test('who plays it, with the buttons that change it', () => {
  const player = (client, change = {}) => ({ client, state: 'online', plays: true, why_not: null, ...change });
  const buttons = (html) => [...String(html).matchAll(/data-action="(\w+)" data-run="nemesis\/20261205-110000" data-client="(\w+)"/g)].map((m) => `${m[1]} ${m[2]}`);

  const some = views.players(data({ players: [player('mac'), player('dell', { state: 'offline' }), player('msi', { plays: false }),
    player('old', { plays: false, why_not: 'it is paused' })] }));
  assert.deepEqual(buttons(some), ['exclude mac', 'exclude dell', 'include msi']);
  assert.match(text(some), /^mac plays, online Exclude dell plays, offline Exclude msi doesn’t play, online Include old doesn’t play, online, can’t play it: it is paused An excluded/);

  // One listed that can't play it doesn't keep the run going
  const last = views.players(data({ players: [player('mac'), player('old', { why_not: 'it is paused' }), player('msi', { plays: false })] }));
  assert.deepEqual(buttons(last), ['exclude old', 'include msi']);
  assert.match(text(last), /mac plays, online, the only one that can play it old/);
  assert.equal(String(views.players(data({ players: [] }))), '');
});

test('tallies read as bot-report prints them', () => {
  const shown = text(views.tallies(data()));
  assert.match(shown, /^Games Count Failed Round End All 10 1 2 ×4, \? ×6 allDead ×10 Branches 2 0 2 ×2 allDead ×2 Seeds played: 1-10 \.$/);
  assert.match(text(views.tallies(data({ tallies: { keys: [], seeds: '', groups: [] } }))), /^Nothing to count/);
});

test('a branched game’s lines are explained when they make more games than results', () => {
  const branched = data();
  branched.tallies.groups[0].games = 14;
  assert.match(text(views.tallies(branched)), /so 10 results make 14 games here/);
});

test('failures', () => {
  const group = {
    key: 'signature-ab', cluster: null, title: 'LogicException: Nothing', count: 60,
    games: [{ id: 4, name: '5p coop, seed 7', message: null, client: 'mac' }, { id: 5, name: 'old', message: 'Nothing 2', client: null }],
  };
  const [html, clustered] = views.failures(data({ failures: [group, { ...group, key: 'cluster-3', cluster: { id: 3, status: 'new' }, count: 2 }] }));
  assert.equal(text(html), '60 LogicException: Nothing 5p coop, seed 7 on mac old Nothing 2 The first 2 of 60.');
  assert.match(String(html), /data-key="signature-ab".*href="\/failures\/4"/s);
  assert.match(String(clustered), /href="\/clusters\/3">Cluster 3<\/a>, new/);
  assert.doesNotMatch(text(clustered), /The first/);
  assert.equal(text(views.failures(data())[0]), 'No game failed.');
  const fresh = data();
  fresh.run.counts.pass = 0;
  assert.equal(text(views.failures(fresh)[0]), 'No failures yet.');
});

test('job errors', () => {
  const error = { id: 9, name: '5p coop, seed 7', client: 'mac', attempt: 2, kind: 'memory', at: '2026-12-05T11:00:00Z', text: null };
  const items = views.errors(data({ errors: { total: 3, latest: [error, { ...error, id: 8, attempt: null, kind: 'crash', text: 'Segfault' }] } }), NOW);
  assert.match(text(items[0]), /^Killed for memory 5p coop, seed 7 on mac, attempt 2, \d\d:\d\d The client sent no text\.$/);
  assert.match(text(items[1]), /^Crash 5p coop, seed 7 on mac, \d\d:\d\d Segfault$/);
  assert.equal(text(items[2]), 'The latest 2 of 3.');
  assert.equal(views.errors(data({ errors: { total: 1, latest: [error] } }), NOW).length, 1);
  assert.match(text(views.errors(data(), NOW)[0]), /^No crashes/);
  for (const kind of ['crash', 'timeout', 'memory', 'setup']) {
    assert.doesNotMatch(String(views.errors(data({ errors: { total: 1, latest: [{ ...error, kind }] } }), NOW)[0]), /undefined/);
  }
});

test('the histogram', () => {
  assert.match(text(views.durations(null)), /^No game has a time/);
  const html = views.durations({ width_s: 30, bars: [400, 0, 1], open: true, median_ms: 5000, max_ms: 125000 });
  const shown = text(html);
  for (const part of ['Half the games took under 5.0 s. The longest took 2 min 5 s.', '0 to 30 s 400 games , 100%', '30 s to 1 min 0 games , 0%',
    '1 min or longer 1 game , under 1%', '30 s a bar; the tallest is 400 games. The last bar has every longer game too.']) {
    assert.ok(shown.includes(part), `"${part}" in "${shown}"`);
  }
  assert.deepEqual([...String(html).matchAll(/height:([\d.]+)%/g)].map((m) => m[1]), ['100.0', '0', '1.0']);
  assert.doesNotMatch(text(views.durations({ width_s: 1, bars: [1], open: false, median_ms: 1, max_ms: 1 })), /longer game too/);
});

test('axis times', () => {
  assert.deepEqual([0, 45, 60, 90, 3600].map(views.axisTime), ['0', '45 s', '1 min', '1.5 min', '60 min']);
});

test('settings and the command', () => {
  const html = views.settings(data());
  assert.match(text(html), /^Seeds 1-20 Environment BOT_BRANCH=1 Code 0123456789 bin\/farm run nemesis --seeds 1-20 Copy command/);
  const imported = data({ command: null });
  imported.run.env = {};
  assert.match(text(views.settings(imported)), /None set .* imported/);
  assert.doesNotMatch(String(views.settings(imported)), /data-action="copy"/);
  const replay = data({ command: null });
  replay.run.origin = 'replay:12';
  assert.match(text(views.settings(replay)), /^Replay of cluster 12 Seeds 1-20 Environment Each game’s own, .* “Restart on current code” plays the same games again\.$/);
  assert.match(String(views.settings(replay)), /href="\/clusters\/12"/);
});

test('what the farm’s data says is text, never HTML', () => {
  const evil = '<img src=x onerror=alert(1)>"';
  const all = data({
    clients: [{ ...data().clients[0], client: evil }], command: evil,
    tallies: { keys: [evil], seeds: evil, groups: [{ label: evil, games: 1, failed: 0, counts: [[[evil, 1]]] }] },
    failures: [{ key: evil, cluster: { id: 1, status: evil }, title: evil, count: 1, games: [{ id: 1, name: evil, message: evil, client: evil }] }],
    errors: { total: 1, latest: [{ id: 1, name: evil, client: evil, attempt: 1, kind: 'crash', at: '2026-12-05T11:00:00Z', text: evil }] },
  });
  all.run.env = { A: evil };
  for (const html of [views.clients(all), views.tallies(all), ...views.failures(all), ...views.errors(all, NOW), views.settings(all)]) {
    assert.doesNotMatch(String(html), /<img/);
  }
});

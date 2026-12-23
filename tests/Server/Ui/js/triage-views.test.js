import assert from 'node:assert/strict';
import test from 'node:test';
import * as views from '../../../../server/assets/triage-views.js';

const NOW = Date.parse('2026-12-05T12:00:00Z');
const FIX = 'abcdef0123'.padEnd(40, '0');
const text = (html) => String(html).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
const form = (fields) => Object.entries(fields).reduce((f, [key, value]) => { f.set(key, value); return f; }, new FormData());

const code = (name, count) => ({ code: name, count, first_seen: '2026-12-01T00:00:00Z', last_seen: '2026-12-05T11:00:00Z' });
const cluster = (change = {}) => ({
  id: 3, project: 'nemesis', status: 'new', title: 'LogicException: <nothing>', count: 1200, last_7_days: 40, on_current: 5,
  first_seen: '2026-12-05T09:00:00Z', last_seen: '2026-12-05T11:00:00Z', fixed_in_commit: null, fixed_at: null, merged_into: null, merged_from: [],
  links: [], codes: [code('0123456789', 5)], replays: [], notes: 0, last_note: null, ...change,
});
const list = (clusters) => ({
  projects: [{ name: 'nemesis', title: 'Nemesis', current_code: '0123456789' }, { name: 'robinson', title: null, current_code: null }], clusters,
});
const page = (change = {}, more = {}) => ({
  cluster: cluster({ notes: [], ...change }), current_code: '0123456789', on_current: 5, others: [],
  members: [{ id: 8, seed: 7, name: '2p, seed 7', code: '0123456789', client: 'mac', at: '2026-12-05T11:00:00Z' },
    { id: 7, seed: 9, name: 'old', code: null, client: null, at: '2026-12-05T10:00:00Z' }], ...more,
});

test('the list, and its filters', () => {
  const data = list([
    cluster({ last_note: { author: 'claude', body: '## Cause\nmore' }, codes: ['a', 'b', 'c', 'd', 'e'].map((c) => code(c, 1)) }),
    cluster({ id: 4, project: 'robinson', status: 'fix-pending', title: 'other', last_seen: null, codes: [code(null, 1)] }),
  ]);
  const all = text(views.list(data, { project: '', status: '' }, NOW));
  assert.match(all, /New LogicException: &lt;nothing&gt; Claude: Cause nemesis 40 1,200 5 1,195 a b c and 2 older ones 1 h ago first/);
  assert.match(all, /Fix pending other robinson .* unknown$/);
  const one = text(views.list(data, { project: 'nemesis', status: 'new,regressed' }, NOW));
  assert.doesNotMatch(one, /other|Project/);
  assert.match(text(views.list(data, { project: '', status: 'flaky' }, NOW)), /^No clusters like that/);
  assert.match(text(views.list(list([]), { project: '', status: '' }, NOW)), /^No failures yet/);

  const filters = String(views.filters(data, { project: 'robinson', status: 'fix-pending' }));
  assert.match(filters, /value="robinson" selected/);
  assert.match(filters, /value="fix-pending" selected *>Fix pending \(1\)/);
  assert.match(filters, /value="new,regressed" +>New or regressed \(0\)/);
  assert.match(String(views.filters(data, { project: '', status: 'new,flaky' })), /value="new,flaky" selected *>new,flaky \(1\)/);
});

test('a cluster’s header', () => {
  assert.match(text(views.header(page(), NOW)), /New 1,200 failures, 40 in the last 7 days, 5 on the current code 0123456789 \. Last seen 1 h ago , first/);
  const fixed = text(views.header(page({ status: 'fixed', fixed_in_commit: FIX, fixed_at: '2026-12-05T11:00:00Z', merged_from: [1, 2] }), NOW));
  assert.match(fixed, /Fixed in abcdef0123 , /);
  assert.match(fixed, /Merged into it: cluster 1 , cluster 2/);
  const merged = page({ status: 'regressed', fixed_in_commit: FIX, merged_into: 9, count: 0, last_seen: null }, { current_code: null });
  assert.match(text(views.header(merged, NOW)), /Regressed after a fix in abcdef0123 0 failures, 40 in the last 7 days\. This cluster was merged into cluster 9/);
});

test('the status form sends only a change', () => {
  const fresh = String(views.statusForm(cluster()));
  assert.match(fresh, /value="regressed"  disabled>/);
  assert.match(fresh, /id="fixed-in" hidden/);
  const fixed = cluster({ status: 'fixed', fixed_in_commit: FIX });
  assert.match(String(views.statusForm(fixed)), new RegExp(`value="${FIX}"`));

  assert.equal(views.statusChange(form({ status: 'new', fixed_in: '' }), cluster()), null);
  assert.deepEqual(views.statusChange(form({ status: 'flaky', fixed_in: 'x' }), cluster()), { status: 'flaky' });
  assert.equal(views.statusChange(form({ status: 'fixed', fixed_in: ' ' }), cluster()), null);
  assert.deepEqual(views.statusChange(form({ status: 'fixed', fixed_in: ' HEAD ' }), cluster()), { status: 'fixed', fixed_in: 'HEAD' });
  assert.equal(views.statusChange(form({ status: 'fixed', fixed_in: FIX }), fixed), null);
  assert.deepEqual(views.statusChange(form({ status: 'fixed', fixed_in: 'x' }), fixed), { status: 'fixed', fixed_in: 'x' });
});

test('links, merge, split', () => {
  const linked = cluster({ links: [{ kind: 'bug', ref: '12' }, { kind: 'cluster', ref: '4' }, { kind: 'commit', ref: FIX }] });
  const html = String(views.links(linked));
  assert.match(html, /href="https:\/\/boardgamearena\.com\/bug\?id=12"/);
  assert.match(html, /href="\/clusters\/4"/);
  assert.match(html, />abcdef0123</);
  assert.equal(html.match(/data-action="unlink"/g).length, 3);
  assert.doesNotMatch(String(views.links({ ...linked, merged_into: 9 })), /button/);
  assert.match(text(views.links(cluster())), /^No links/);

  const other = { id: 4, status: 'wontfix', title: 'other' };
  assert.match(text(views.mergeForm([other])), /4, won’t fix: other Merge$/);
  assert.match(text(views.mergeForm([])), /no other cluster/);
  assert.match(views.mergeQuestion(cluster(), other).text, /^Its 1,200 failures .*“other”, which stays won’t fix\.$/);
  assert.match(views.splitQuestion(cluster(), 1).text, /like it will/);
  assert.equal(views.splitQuestion(cluster(), 2).title, 'Move 2 failures to a new cluster?');
});

test('notes', () => {
  const notes = [{ id: 2, cluster: 3, author: 'pavel', at: '2026-12-05T11:00:00Z', body: '**b**' }, { id: 1, cluster: 1, author: 'claude', at: '2026-12-05T10:00:00Z', body: '<i>' }];
  const [first, second] = views.notes(cluster({ notes }), NOW).map(String);
  assert.match(first, /data-key="note-2"[\s\S]*Pavel[\s\S]*<strong>b<\/strong>/);
  assert.match(second, /, on cluster 1[\s\S]*&lt;i&gt;/);
  assert.match(first, /data-action="delete-note" data-note="2"/);
  assert.doesNotMatch(String(views.notes(cluster({ notes, merged_into: 9 }), NOW)[0]), /button/);
  assert.deepEqual(views.deleteNoteQuestion(notes[0]), {
    title: 'Delete Pavel’s note?', button: 'Delete note', text: '“b” is deleted for good. This can’t be undone.',
  });
  assert.match(String(views.notes(cluster({ notes: [] }), NOW)[0]), /No notes yet/);
});

test('a bar per code', () => {
  const some = String(views.codeBars(page({ codes: [code('0123456789', 5), code(null, 10)] })));
  assert.match(some, /flex:0 0 50\.0%[\s\S]*current[\s\S]*unknown[\s\S]*flex:0 0 100\.0%/);
  assert.doesNotMatch(some, /details/);
  assert.match(text(views.codeBars(page({ codes: Array.from({ length: 14 }, (_, i) => code(`c${i}`, 1)) }))), /2 older codes c12/);
  assert.match(text(views.codeBars(page({ codes: [] }))), /^No failures/);
});

const replay = (change = {}) => ({
  run: 'nemesis/20261205-113000', code: 'abcdef0123', commit: FIX, status: 'done', created_at: '2026-12-05T11:30:00Z', finished_at: '2026-12-05T11:40:00Z',
  total: 4, played: 4, failed: 0, elsewhere: [], ...change,
});

test('replays, and when one settles the cluster', () => {
  const show = (replays, change = {}) => String(views.replays(cluster({ replays, ...change }), NOW));
  const button = /data-action="mark-fixed"/;
  assert.match(text(show([])), /^No replays yet/);
  const clean = show([replay()]);
  assert.match(text(clean), /^Done \d\d:\d\d on abcdef0123 4 of 4 games played, none failed like this\. Mark fixed in abcdef0123$/);
  assert.match(clean, /href="\/runs\/nemesis\/20261205-113000"/);
  assert.match(text(show([replay({ commit: null, code: 'abcdef0123+01234567' })])), /Mark fixed…$/);

  const failed = show([replay({ failed: 1, elsewhere: [{ id: 4, status: 'new', title: '<b>', count: 2 }] })]);
  assert.match(text(failed), /4 of 4 games played, 1 failed like this , 2 failed in cluster 4 \.$/);
  assert.match(failed, /href="\/clusters\/4" title="&lt;b&gt;"/);
  assert.match(text(show([replay({ played: 3 })])), /1 game got no result\.$/);
  assert.doesNotMatch(text(show([replay({ status: 'running', played: 3 })])), /no result/);
  for (const html of [failed, show([replay({ played: 3 })]), show([replay({ status: 'running' })]), show([replay({ status: 'stopped' })]), show([replay({ total: 0, played: 0 })]),
    show([replay()], { status: 'fixed' }), show([replay()], { merged_into: 9 }), show([replay({ failed: 1 }), replay()])]) {
    assert.doesNotMatch(html, button);
  }
  assert.match(show([replay({ elsewhere: [{ id: 4, status: 'new', title: 't', count: 2 }] }), replay({ failed: 1 })]), button);
  assert.match(text(views.fixedDialog(replay({ code: 'abcdef0123+01234567' }))), /ran on abcdef0123\+01234567 , which had changes/);
});

test('the bars count the replayed games too', () => {
  const both = String(views.codeBars(page({
    codes: [code('0123456789', 5), code('old', 10)], replays: [replay(), replay({ code: '0123456789', played: 6, failed: 1 }), replay({ code: 'none', played: 1, failed: 1 })],
  })));
  assert.match(text(both), /^abcdef0123 0 \+ 4 ok 0123456789 5 \+ 5 ok current old 10 “ok” games/);
  assert.match(both, /class="fail" style="flex:0 0 50\.0%"><\/i><i class="pass" style="flex:0 0 50\.0%"/);
  assert.doesNotMatch(String(views.codeBars(page())), /ok/);
});

test('the failures of a cluster', () => {
  const html = String(views.members(page(), NOW));
  assert.match(html, /name="failure" value="8"/);
  assert.match(text(html), /2p, seed 7 7 0123456789 mac .* old 9 unknown – /);
  assert.match(text(html), /The latest 2 of 1,200\. Show more$/);
  const two = page({ count: 2, merged_into: 9 });
  assert.doesNotMatch(String(views.members(two, NOW)), /checkbox|Show more/);
  assert.match(text(views.members(page({}, { members: [] }), NOW)), /^No failures/);
});

test('one failure', () => {
  const data = {
    failure: {
      id: 8, project: 'nemesis', seed: 7, name: '2p, seed 7', code: '0123456789', run: 'nemesis/20261205-110000', client: 'mac', at: '2026-12-05T11:00:00Z',
      source: 'farm', duration_ms: 23411, env: { BOT_BRANCH: '1' }, class: 'LogicException', message: 'no <b>', frame: 'modules/php/A.php:3', check: null, move: 0,
    },
    cluster: { id: 3, status: 'new', title: 'C' }, replay: 'BOT_SEEDS=7 composer bot',
  };
  const facts = text(views.facts(data, NOW));
  assert.match(facts, /^LogicException: no &lt;b&gt; New Cluster 3 : C Game 2p, seed 7 Seed 7 Failed at move 0 In the game’s code modules\/php\/A\.php:3 Code/);
  assert.match(facts, /Client mac .* Game length 23\.4 s Environment BOT_BRANCH=1$/);
  assert.doesNotMatch(facts, /Rule/);
  assert.match(text(views.replay(data)), /BOT_SEEDS=7 composer bot Copy command Run it in nemesis’s repo\. .* failed on 0123456789 \.$/);

  const imported = { ...data, cluster: null, replay: null, failure: { ...data.failure, class: null, message: null, frame: null, code: null, run: null, client: null, source: 'import', duration_ms: null, env: null } };
  assert.match(text(views.facts(imported, NOW)), /^No message In no cluster .* Code unknown Run Unknown Client Imported/);
  assert.match(text(views.replay(imported)), /has no replay command/);
  assert.match(text(views.replay({ ...imported, replay: 'x' })), /The game was imported/);
  assert.match(text(views.facts({ ...imported, failure: { ...imported.failure, source: 'farm' } }, NOW)), /Client Unknown/);
});

test('the text’s sections: the message is open', () => {
  const [message, moves] = views.text([{ key: 'message', title: 'Message', body: 'a' }, { key: 'moves', title: 'Moves', body: 'a\nb' }]).map(String);
  assert.match(message, /data-section="message" open>/);
  assert.match(moves, /data-section="moves" >[\s\S]*2 lines/);
});

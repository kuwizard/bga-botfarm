import assert from 'node:assert/strict';
import test from 'node:test';
import { fetchClient, fetchMetrics, fetchRun, fetchState, post } from '../../../../server/assets/api.js';
import { ago, clock, duration, gameTime, gb, mb, plural, times } from '../../../../server/assets/format.js';
import { html } from '../../../../server/assets/html.js';
import { sparkline } from '../../../../server/assets/sparkline.js';

const NOW = Date.parse('2026-12-05T12:00:30Z');

test('html escapes values, not its own parts', () => {
  assert.equal(String(html`<b title="${'"x"'}">${"<i>&'"}</b>`), '<b title="&quot;x&quot;">&lt;i&gt;&amp;&#39;</b>');
  assert.equal(String(html`${[html`<i>1</i>`, '<']}${null}${undefined}${false}${0}`), '<i>1</i>&lt;0');
});

test('numbers', () => {
  assert.deepEqual([plural(1, 'game'), plural(0, 'game'), plural(1200, 'game')], ['1 game', '0 games', '1,200 games']);
  assert.deepEqual([times(0.34), times(1), times(1.66)], ['0.3×', '1.0×', '1.7×']);
  assert.deepEqual([gb(7900), mb(1433.6)], ['7.7', '1,434 MB']);
});

test('durations', () => {
  assert.deepEqual([-5, 0, 59.4, 60, 3599, 3600, 7800, 86400, 97200].map(duration),
    ['0 s', '0 s', '59 s', '1 min', '59 min', '1 h', '2 h 10 min', '1 d', '1 d 3 h']);
  assert.equal(ago('2026-12-05T12:00:27Z', NOW), '3 s ago');
  assert.deepEqual([0, 940, 59_940, 59_960, 125_400].map(gameTime), ['0.0 s', '0.9 s', '59.9 s', '1 min', '2 min 5 s']);
});

test('clock names the day only when it isn’t today, in the viewer’s zone', () => {
  assert.equal(clock('2026-12-05T09:05:00Z', NOW, 'UTC'), '09:05');
  assert.equal(clock('2026-12-04T22:05:00Z', NOW, 'UTC'), 'Fri 4 Dec, 22:05');
  assert.equal(clock('2026-12-04T22:05:00Z', NOW, 'Europe/Moscow'), '01:05');
});

test('sparkline', () => {
  const at = (minute, value) => ({ minute: `2026-12-05T${minute}:00Z`, value });
  const svg = String(sparkline([at('10:00', 5), at('11:00', 100), at('11:01', 50), at('11:02', null), at('11:30', 25), at('12:00', 500)], {
    now: NOW, minutes: 60, max: 100, floor: 10, label: 'Memory',
  }));
  // Too old is left out; missing minutes split the line; a value over the top stays inside
  assert.deepEqual([...svg.matchAll(/<polyline points="([^"]+)"/g)].map((m) => m[1]), ['0,0 4,18', '120,27 120,27', '240,0 240,0']);
  assert.match(svg, /<line x1="0" x2="240" y1="32.4" y2="32.4"\/>/);
  assert.doesNotMatch(String(sparkline([], { now: NOW, minutes: 60, max: 100, label: '' })), /<line|<poly/);
});

test('the API client', async (t) => {
  const calls = [];
  const answer = (...reply) => t.mock.method(globalThis, 'fetch', async (...args) => {
    calls.push(args);
    return new Response(...reply);
  });

  answer('{"runs":[]}', { headers: { ETag: '"abc"' } });
  assert.deepEqual(await fetchState('old'), { data: { runs: [] }, etag: 'abc' });
  assert.match(calls.at(-1)[0], /^\/api\/ui\/state\?tz=.+&since=old$/);

  answer('{"run":{}}', { headers: { ETag: '"def"' } });
  assert.deepEqual(await fetchRun('nemesis/20261205-120110', 'old'), { data: { run: {} }, etag: 'def' });
  assert.equal(calls.at(-1)[0], '/api/ui/runs/nemesis/20261205-120110?since=old');

  await fetchClient('2', 'warn', 'old');
  assert.equal(calls.at(-1)[0], '/api/ui/clients/2?level=warn&since=old');
  await fetchMetrics('2');
  assert.equal(calls.at(-1)[0], '/api/ui/clients/2/metrics?');

  answer(null, { status: 304 });
  assert.equal(await fetchState('abc'), null);

  answer('{"error":"refused","message":"Cannot pause x: it is done"}', { status: 409 });
  await assert.rejects(post('runs/x/pause'), { message: 'Cannot pause x: it is done' });
  await assert.rejects(fetchState(''), { message: 'Cannot pause x: it is done', status: 409 });

  answer('<b>Fatal error</b>', { status: 500 });
  await assert.rejects(post('sync'), { message: 'The server answered 500' });

  answer('{"lines":2}');
  assert.deepEqual(await post('sync', { a: 1 }), { lines: 2 });
  assert.deepEqual([calls.at(-1)[0], calls.at(-1)[1].method, calls.at(-1)[1].body], ['/api/ui/sync', 'POST', '{"a":1}']);

  t.mock.method(globalThis, 'fetch', async () => { throw new TypeError('Failed to fetch'); });
  await assert.rejects(post('sync'), /No answer from the server/);
});

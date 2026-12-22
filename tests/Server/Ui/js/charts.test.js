import assert from 'node:assert/strict';
import test from 'node:test';
import * as charts from '../../../../server/assets/charts.js';

const NOW = '2026-12-05T12:00:30Z';
const TO = Date.parse('2026-12-05T12:00:00Z') / 60000;
const client = { metrics: { mem_total_mb: 8192 }, settings: { mem_floor_pct: 25 } };

const metrics = (minutes, change = {}) => {
  const all = (value) => minutes.map(() => value);
  return { server: { time: NOW }, hours: 24, minutes, mem_avail_mb: all(4096), swap_used_mb: all(0), php_rss_mb: all(3000), mysql_rss_mb: all(null),
    workers: all(3), games: all(2), cpu_pct: all(50), ...change };
};
const text = (html) => String(html).replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
const curves = (html) => [...String(html).matchAll(/class="curve" d="([^"]*)"/g)].map((m) => m[1]);

test('scales end on round numbers, and so do their halves', () => {
  assert.deepEqual([0, 1, 1.2, 3, 5, 7, 9, 10, 11, 35, 250].map(charts.niceTop), [1, 1, 2, 4, 6, 8, 10, 10, 20, 40, 400]);
});

test('games a minute are over the last ten', () => {
  assert.deepEqual(charts.gamesPerMin([1, 2, 10, 11, 40], [10, 20, 0, 5, 1]), [1, 3, 3, 2.5, 0.1]);
});

test('each measure has its own scale, and memory the computer’s', () => {
  const { from, to, charts: all } = charts.prepare(metrics([TO - 1]), client);
  assert.deepEqual([from, to], [TO - 1440, TO]);
  assert.deepEqual(all.map((c) => [c.key, c.top, c.floor]), [
    ['mem_avail_mb', 8192, 2048], ['swap_used_mb', 1024, null], ['php_rss_mb', 4096, null], ['mysql_rss_mb', 1024, null],
    ['workers', 4, null], ['games_per_min', 1, null], ['cpu_pct', 100, null],
  ]);
  const unknown = charts.prepare(metrics([TO - 1], { mem_avail_mb: [0], workers: [0] }), { ...client, metrics: null }).charts;
  assert.deepEqual([unknown[0].top, unknown[0].floor, unknown[4].top], [1, null, 2]);
});

test('the lines break where minutes or values are missing', () => {
  const data = metrics([TO - 1440, TO - 1439, TO - 720, TO - 2, TO - 1, TO], { mem_avail_mb: [8192, 4096, 4096, 0, null, 8192] });
  const shown = charts.charts(charts.prepare(data, client), 'UTC');
  const [memory, , , mysql] = curves(shown);
  assert.equal(memory, 'M0 0L0.5 48M360 48L360 48M719 96L719 96M720 0L720 0');
  assert.equal(mysql, '');
  assert.match(String(shown), /class="floor" d="M0 72H720"/);
  const words = text(shown);
  for (const part of ['Available memory floor 2.0 GB', '8.0 GB 4.0 GB 0', '100% 50% 0', '18:00 00:00 06:00 12:00']) {
    assert.ok(words.includes(part), `"${part}" in "${words}"`);
  }
  assert.doesNotMatch(String(shown), /NaN|undefined/);
});

test('no heartbeat in 24 hours', () => {
  assert.match(text(charts.charts(charts.prepare(metrics([]), client))), /nothing to chart/);
  assert.equal(text(charts.hourly(metrics([]))), 'Nothing yet.');
});

test('hour marks follow the viewer’s clock', () => {
  const at = (iso) => Date.parse(iso) / 60000;
  const marks = (zone) => charts.hourMarks(TO - 1440, TO, zone).map(([minute, time]) => `${minute - TO} ${time}`);
  assert.deepEqual(marks('UTC'), ['-1440 12:00', '-1080 18:00', '-720 00:00', '-360 06:00', '0 12:00']);
  assert.deepEqual(marks('Asia/Kolkata'), ['-1410 18:00', '-1050 00:00', '-690 06:00', '-330 12:00']);
  // The night the clocks go back
  assert.deepEqual(charts.hourMarks(at('2026-10-24T21:00:00Z'), at('2026-10-25T06:00:00Z'), 'Europe/Berlin').map(([, time]) => time), ['00:00', '06:00']);
});

test('the nearest minute', () => {
  const minutes = [10, 11, 20];
  assert.deepEqual([0, 10, 11, 14, 16, 99].map((minute) => charts.nearest(minutes, minute)), [0, 0, 1, 1, 2, 2]);
  assert.equal(charts.nearest([5], 7), 0);
});

test('the table by the hour, the newest first', () => {
  const data = metrics([TO - 1440, TO - 2, TO - 1, TO], { mem_avail_mb: [1024, 2048, 1536, 4096], cpu_pct: [null, 10, 20, 90], games: [1, 2, 3, 4] });
  const rows = [...String(charts.hourly(data, 'UTC')).matchAll(/<tr><td>.*?<\/tr>/gs)].map((m) => text(m[0]));
  assert.deepEqual(rows, [
    'Sat 12:00 4.0 GB 0.0 GB 2.9 GB – 3 4 90%',
    'Sat 11:00 1.5 GB 0.0 GB 2.9 GB – 3 5 15%',
    'Fri 12:00 1.0 GB 0.0 GB 2.9 GB – 3 1 –',
  ]);
});

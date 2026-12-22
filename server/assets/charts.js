// The client page's 24 h charts: one measure each, on one time axis, so nothing is told apart by colour alone.
// Pure functions; client.js moves the crosshair.
import { gb, rate } from './format.js';
import { html } from './html.js';

const W = 720;
const H = 96;
const RATE_WINDOW_MIN = 10; // as every other games/min on the dashboard

const inGb = (value) => `${gb(value)} GB`;
const whole = (value) => String(Math.round(value));

/** What is charted: `column` of the metrics, `top` of the scale for its highest value. */
const CHARTS = [
  { key: 'mem_avail_mb', title: 'Available memory', tone: 'green', show: inGb, top: (max, total) => Math.max(total, max) },
  { key: 'swap_used_mb', title: 'Swap used', tone: 'red', show: inGb, top: gbTop },
  { key: 'php_rss_mb', title: 'PHP memory', tone: 'blue', show: inGb, top: gbTop },
  { key: 'mysql_rss_mb', title: 'MySQL memory', tone: 'purple', show: inGb, top: gbTop },
  { key: 'workers', title: 'Workers', tone: 'plain', show: whole, top: (max) => Math.max(2, niceTop(max)) },
  { key: 'games_per_min', title: 'Games/min', tone: 'plain', show: rate, top: (max) => niceTop(Math.max(max, 1)) },
  { key: 'cpu_pct', title: 'CPU', tone: 'plain', show: (value) => `${Math.round(value)}%`, top: () => 100 },
];

/** The next of 1, 2, 4, 6, 8, 10, 20, 40…: its half is a round number too. */
export function niceTop(max) {
  if (max <= 0) return 1;
  const unit = 10 ** Math.floor(Math.log10(max));
  return [1, 2, 4, 6, 8, 10].find((step) => step * unit >= max) * unit;
}

function gbTop(max) {
  return niceTop(Math.max(max / 1024, 1)) * 1024;
}

/** Games a minute over the 10 min up to each minute. A minute without a heartbeat had no games. */
export function gamesPerMin(minutes, games) {
  let sum = 0;
  let first = 0;
  return minutes.map((minute, i) => {
    sum += games[i];
    while (minutes[first] <= minute - RATE_WINDOW_MIN) sum -= games[first++];
    return sum / RATE_WINDOW_MIN;
  });
}

/**
 * The metrics as the charts use them.
 *
 * @param data `/api/ui/clients/<id>/metrics` @param client as in the state, for its memory and floor
 * @returns {minutes, from, to, charts: [{key, title, tone, show, values, top, floor}]}, from and to in minutes since 1970
 */
export function prepare(data, client) {
  const to = Math.floor(Date.parse(data.server.time) / 60000);
  const columns = { ...data, games_per_min: gamesPerMin(data.minutes, data.games) };
  const total = client.metrics?.mem_total_mb ?? 0;
  return {
    minutes: data.minutes, from: to - data.hours * 60, to,
    charts: CHARTS.map(({ top, ...chart }) => {
      const values = columns[chart.key];
      const max = values.reduce((a, b) => Math.max(a, b ?? 0), 0);
      const floor = chart.key === 'mem_avail_mb' && total > 0 ? (total * client.settings.mem_floor_pct) / 100 : null;
      return { ...chart, values, floor, top: top(max, total) || 1 };
    }),
  };
}

/** One line per stretch without gaps: a minute without a value is a hole, not a slope. */
function paths(minutes, values, x, y) {
  const pieces = [];
  let last = null;
  values.forEach((value, i) => {
    if (value === null) return;
    if (last === null || minutes[i] - last > 1) pieces.push([]);
    pieces.at(-1).push([x(minutes[i]), y(value)]);
    last = minutes[i];
  });
  const line = (piece) => `M${(piece.length === 1 ? [piece[0], piece[0]] : piece).map((p) => p.join(' ')).join('L')}`;
  return {
    curve: pieces.map(line).join(''),
    wash: pieces.map((piece) => `${line(piece)}L${piece.at(-1)[0]} ${H}L${piece[0][0]} ${H}Z`).join(''),
  };
}

const round = (n) => Math.round(n * 10) / 10;

/** Every 6 h by the viewer's clock: [minute, "18:00"]. `zone` is for the tests. */
export function hourMarks(from, to, zone = undefined) {
  const format = new Intl.DateTimeFormat('en-GB', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: zone });
  const marks = [];
  // Zones are off by quarters of an hour, and days by an hour twice a year, so the clock is asked
  for (let minute = Math.ceil(from / 15) * 15; minute <= to; minute += 15) {
    const time = format.format(minute * 60000);
    if (/^(00|06|12|18):00$/.test(time)) marks.push([minute, time]);
  }
  return marks;
}

function chart(c, { minutes, from, to }, marks) {
  const x = (minute) => round(((minute - from) / (to - from)) * W);
  const y = (value) => round(H - (Math.min(value, c.top) / c.top) * H);
  const { curve, wash } = paths(minutes, c.values, x, y);
  const left = (minute) => `left:${round((100 * (minute - from)) / (to - from))}%`;
  return html`<figure class="chart ${c.tone}" data-chart="${c.key}">
    <figcaption><span>${c.title}${c.floor !== null && html` <small>floor ${c.show(c.floor)}</small>`}</span><span data-readout></span></figcaption>
    <div class="plot" tabindex="0" role="slider" aria-label="${c.title}, minute by minute" aria-valuemin="${from}" aria-valuemax="${to}">
      <svg viewBox="0 0 ${W} ${H}" preserveAspectRatio="none" aria-hidden="true">
        <path class="grid" d="M0 0H${W}M0 ${H / 2}H${W}M0 ${H}H${W}"/>
        ${c.floor !== null && html`<path class="floor" d="M0 ${y(c.floor)}H${W}"/>`}
        <path class="wash" d="${wash}"/><path class="curve" d="${curve}"/>
      </svg>
      <small style="top:0">${c.show(c.top)}</small><small style="top:50%">${c.show(c.top / 2)}</small><small style="top:100%">0</small>
      <div class="cursor" hidden></div>
    </div>
    <div class="hours">${marks.map(([minute, time]) => html`<small style="${left(minute)}">${time}</small>`)}</div>
  </figure>`;
}

/** @param prepared from prepare() */
export function charts(prepared, zone = undefined) {
  if (prepared.minutes.length === 0) return html`<p class="empty">No heartbeat in the last 24 hours, so there is nothing to chart.</p>`;
  const marks = hourMarks(prepared.from, prepared.to, zone);
  return html`${prepared.charts.map((c) => chart(c, prepared, marks))}`;
}

/** The index of the minute nearest to this one. @param minutes ascending, not empty */
export function nearest(minutes, minute) {
  let low = 0;
  let high = minutes.length - 1;
  while (low < high) {
    const middle = (low + high) >> 1;
    if (minutes[middle] < minute) low = middle + 1;
    else high = middle;
  }
  return low > 0 && minute - minutes[low - 1] <= minutes[low] - minute ? low - 1 : low;
}

// ---- The table

const HOURLY = [
  ['Lowest available', 'mem_avail_mb', Math.min, inGb], ['Most swap', 'swap_used_mb', Math.max, inGb], ['Most PHP', 'php_rss_mb', Math.max, inGb],
  ['Most MySQL', 'mysql_rss_mb', Math.max, inGb], ['Most workers', 'workers', Math.max, whole],
  ['Games', 'games', (...all) => all.reduce((a, b) => a + b, 0), whole],
  ['Mean CPU', 'cpu_pct', (...all) => all.reduce((a, b) => a + b, 0) / all.length, (value) => `${Math.round(value)}%`],
];

/** The last 24 h by the viewer's hours, the newest first. @param data the metrics, as they came */
export function hourly(data, zone = undefined) {
  if (data.minutes.length === 0) return html`<p class="empty">Nothing yet.</p>`;
  const format = new Intl.DateTimeFormat('en-GB', { weekday: 'short', hour: '2-digit', hourCycle: 'h23', timeZone: zone });
  const hours = new Map();
  data.minutes.forEach((minute, i) => {
    const hour = `${format.format(minute * 60000).replace(',', '')}:00`; // the weekday tells today's 14:00 from yesterday's
    if (!hours.has(hour)) hours.set(hour, []);
    hours.get(hour).push(i);
  });
  const cell = ([, key, sum, show], rows) => {
    const values = rows.map((i) => data[key][i]).filter((value) => value !== null);
    return values.length === 0 ? '–' : show(sum(...values));
  };
  return html`<div class="scroll"><table>
    <thead><tr><th>Hour</th>${HOURLY.map(([title]) => html`<th class="number">${title}</th>`)}</tr></thead>
    <tbody>${[...hours].reverse().map(([hour, rows]) => html`<tr><td>${hour}</td>${HOURLY.map((column) => html`<td class="number">${cell(column, rows)}</td>`)}</tr>`)}</tbody>
  </table></div>`;
}

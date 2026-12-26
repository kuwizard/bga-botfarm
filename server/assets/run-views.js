// The run page's parts as HTML, from `/api/ui/runs/<id>`. Pure functions, like views.js.
import { clock, count, gameTime, mb, plural } from './format.js';
import { html } from './html.js';
import { sentence } from './views.js';

const NOTHING = '–';
const clientName = (name) => name ?? 'imported';

// ---- Clients

export function clients(data) {
  if (data.clients.length === 0) return html`<p class="empty">No client has finished a game of this run yet.</p>`;
  const played = data.clients.reduce((sum, c) => sum + c.pass + c.fail, 0);
  const share = (c) => (played === 0 ? NOTHING : `${Math.round((100 * (c.pass + c.fail)) / played)}%`);
  const orNothing = (value, show) => (value === null ? NOTHING : show(value));
  return html`<div class="scroll"><table>
    <thead><tr><th>Client</th><th class="number">Done</th><th class="number">Failed</th>
      <th class="number" title="Crashes, timeouts, memory kills and setup errors; the game is tried again">Errors</th>
      <th class="number" title="Of the games finished so far">Share</th>
      <th class="number">Mean game</th><th class="number">Peak memory</th></tr></thead>
    <tbody>${data.clients.map((c) => html`<tr><td>${clientName(c.client)}</td><td class="number">${count(c.pass + c.fail)}</td>
      <td class="number ${c.fail > 0 && 'error'}">${count(c.fail)}</td><td class="number ${c.errors > 0 && 'warn'}">${count(c.errors)}</td>
      <td class="number">${share(c)}</td><td class="number">${orNothing(c.mean_ms, gameTime)}</td>
      <td class="number">${orNothing(c.peak_rss_mb, mb)}</td></tr>`)}</tbody>
  </table></div>`;
}

/** Who plays an active run, with the buttons that change it; nothing for one that ended. */
export function players(data) {
  const { players: all, run } = data;
  const button = (action, label, p) => html`<button type="button" data-action="${action}" data-run="${run.id}" data-client="${p.client}">${label}</button>`;
  const isLast = (p) => !all.some((o) => o.client !== p.client && o.plays && o.why_not === null);
  const reason = (p) => (p.why_not !== null ? `can’t play it: ${p.why_not}` : p.plays && isLast(p) ? 'the only one that can play it' : null);
  return html`${all.length > 0 && html`<ul class="players">${all.map((p) => html`<li class="${!p.plays && 'out'}">
    <b>${p.client}</b> <span>${[p.plays ? 'plays' : 'doesn’t play', p.state, reason(p)].filter(Boolean).join(', ')}</span>
    ${p.plays ? !isLast(p) && button('exclude', 'Exclude', p) : p.why_not === null && button('include', 'Include', p)}</li>`)}</ul>
  <p class="hint">An excluded client ends the games it is playing. The rest it holds go to the others.</p>`}`;
}

// ---- Tallies

/** `1 ×12, 2 ×40`, as `composer bot-report` prints it */
export const tally = (counts) => counts.map(([value, n], i) => html`<span>${value} ×${n}${i < counts.length - 1 && ','}</span> `);

export function tallies(data) {
  const { keys, groups, seeds } = data.tallies;
  if (groups.length === 0) return html`<p class="empty">Nothing to count yet.</p>`;
  const jobs = data.run.counts.pass + data.run.counts.fail;
  return html`<div class="scroll"><table class="tallies">
    <thead><tr><th>Games</th><th class="number">Count</th><th class="number">Failed</th>${keys.map((key) => html`<th>${sentence(key)}</th>`)}</tr></thead>
    <tbody>${groups.map((g) => html`<tr><td>${g.label ?? 'All'}</td><td class="number">${count(g.games)}</td>
      <td class="number ${g.failed > 0 && 'error'}">${count(g.failed)}</td>${g.counts.map((counts) => html`<td class="tally">${tally(counts)}</td>`)}</tr>`)}</tbody>
  </table></div>
  <p class="hint">Seeds played: <span class="seeds">${seeds}</span>.${
    groups[0].games !== jobs && ` Each ending of a branched game counts, as in the game’s own bot report, so ${plural(jobs, 'result')} make ${plural(groups[0].games, 'game')} here.`}</p>`;
}

// ---- Failures and errors: lists of <details>, each with a data-key

export function failures(data) {
  if (data.failures.length === 0) return [html`<p class="empty" data-key="none">${data.run.counts.pass > 0 ? 'No game failed.' : 'No failures yet.'}</p>`];
  return data.failures.map((g) => html`<details class="group" data-key="${g.key}">
    <summary><b class="number">${count(g.count)}</b> <span>${g.title}</span></summary>
    ${g.cluster !== null && html`<p><a href="/clusters/${g.cluster.id}">Cluster ${g.cluster.id}</a>, ${g.cluster.status}</p>`}
    <ul>${g.games.map((f) => html`<li><a href="/failures/${f.id}">${f.name}</a> ${f.client !== null && html`<small>on ${f.client}</small>`}${
      f.message !== null && html`<br><small>${f.message}</small>`}</li>`)}</ul>
    ${g.count > g.games.length && html`<p class="hint">The first ${g.games.length} of ${count(g.count)}.</p>`}
  </details>`);
}

const KINDS = { crash: 'Crash', timeout: 'Timeout', memory: 'Killed for memory', setup: 'Setup error' };

/** @param now ms, by the server's clock */
export function errors(data, now) {
  const { total, latest } = data.errors;
  if (total === 0) return [html`<p class="empty" data-key="none">No crashes, timeouts, memory kills or setup errors.</p>`];
  return [
    ...latest.map((e) => html`<details class="group" data-key="error-${e.id}">
      <summary><b>${KINDS[e.kind]}</b> <span>${e.name}</span> <small>on ${clientName(e.client)}, ${
        e.attempt !== null && `attempt ${e.attempt}, `}${clock(e.at, now)}</small></summary>
      <pre>${e.text ?? 'The client sent no text.'}</pre>
    </details>`),
    ...(total > latest.length ? [html`<p class="hint" data-key="more">The latest ${latest.length} of ${count(total)}.</p>`] : []),
  ];
}

// ---- Durations

/** Seconds as an axis reads them: "0", "45 s", "2 min", "1.5 min" */
export const axisTime = (s) => (s === 0 ? '0' : s < 60 ? `${s} s` : `${s / 60} min`);

export function durations(d) {
  if (d === null) return html`<p class="empty">No game has a time yet.</p>`;
  const top = Math.max(...d.bars);
  const total = d.bars.reduce((a, b) => a + b, 0);
  const every = Math.ceil(d.bars.length / 6); // labels that fit on a phone
  const range = (i) => (d.open && i === d.bars.length - 1
    ? `${axisTime(i * d.width_s)} or longer` : `${axisTime(i * d.width_s)} to ${axisTime((i + 1) * d.width_s)}`);
  return html`<figure class="histogram">
    <p>Half the games took under ${gameTime(d.median_ms)}. The longest took ${gameTime(d.max_ms)}.</p>
    <ol>${d.bars.map((n, i) => html`<li tabindex="0" aria-label="${range(i)}: ${plural(n, 'game')}">
      <span class="tip">${range(i)}<br><b>${plural(n, 'game')}</b>, ${share(n, total)}</span>
      <i style="height:${n === 0 ? 0 : Math.max(1, (100 * n) / top).toFixed(1)}%"></i>
      ${i % every === 0 && html`<small>${axisTime(i * d.width_s)}</small>`}</li>`)}</ol>
    <figcaption>Games by how long they took, ${axisTime(d.width_s)} a bar; the tallest is ${plural(top, 'game')}.${
      d.open && ' The last bar has every longer game too.'}</figcaption>
  </figure>`;
}

function share(n, total) {
  const percent = (100 * n) / total;
  return n > 0 && percent < 1 ? 'under 1%' : `${Math.round(percent)}%`;
}

// ---- Settings

export function settings(data) {
  const r = data.run;
  const env = Object.entries(r.env);
  const row = (label, value) => html`<div><dt>${label}</dt><dd>${value}</dd></div>`;
  const cluster = r.origin?.startsWith('replay:') ? r.origin.slice('replay:'.length) : null;
  return html`<dl class="settings">
    ${cluster !== null && row('Replay of', html`<a href="/clusters/${cluster}">cluster ${cluster}</a>`)}
    ${row('Seeds', html`<code class="seeds">${r.seeds}</code>`)}
    ${row('Environment', cluster !== null ? 'Each game’s own, as when it failed' : env.length === 0 ? 'None set' : env.map(([key, value]) => html`<code>${key}=${value}</code> `))}
    ${row('Code', html`<code>${r.code}</code>`)}
  </dl>
  ${data.command === null ? html`<p class="hint">${cluster !== null ? '“Restart on current code” plays the same games again.' : 'These games were imported, so there is no command that makes the run again.'}</p>` : html`
  <div class="command"><code id="command">${data.command}</code><button type="button" data-action="copy">Copy command</button></div>
  <p class="hint">Run it in the botfarm repo. It plays the same games on the code ${r.project}’s repo has then, not on ${r.code}.</p>`}`;
}

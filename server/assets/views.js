// The overview's parts as HTML, from `/api/ui/state`. Pure functions: tests/Server/Ui/js drives them under Node.
import { ago, clock, count, duration, gb, plural, times } from './format.js';
import { html } from './html.js';
import { sparkline } from './sparkline.js';

const SPARKLINE_MIN = 60;
export const ACTIVE = ['queued', 'running', 'paused', 'stopping'];

/** A time that page.js keeps counting between two states. */
export const agoTag = (iso, now) => html`<time datetime="${iso}" data-ago title="${clock(iso, now)}">${ago(iso, now)}</time>`;

// ---- Top bar

export function totals(state) {
  const t = state.totals;
  const item = (value, label) => html`<span><b>${value}</b> ${label}</span>`;
  return html`${item(count(t.games_today), 'games today')}${
    item(t.active_runs, t.active_runs === 1 ? 'active run' : 'active runs')}${item(`${t.clients_online} of ${t.clients}`, 'clients online')}`;
}

export function lastSync(sync, now) {
  if (sync === null) return html`Never synced`;
  const { lines, waiting, errors } = sync.export;
  const failed = Object.entries(errors);
  return html`${agoTag(sync.at, now)}: ${plural(lines, 'result')} exported, ${
    sync.clients.length === 0 ? 'no client online to ask' : `asked ${sync.clients.join(', ')}`}${
    waiting.length > 0 && html`<br><span class="warn">Waiting for a missing repo: ${waiting.join(', ')}</span>`}${
    failed.map(([project, why]) => html`<br><span class="error">${project}: ${why}</span>`)}`;
}

// ---- Going offline

export const isReady = (away) => away.left || away.waiting.length === 0;

/** What the bar under the top says while the Mac is going offline, or was. @param away the state's, not null */
export function away(a) {
  const left = a.pending > 0 && html` ${plural(a.pending, 'game')} stay here until you are back.`;
  let text;
  if (a.left) text = html`<b>You were offline.</b> Clients send their results by themselves. The farm goes back to normal after 10 minutes online.`;
  else if (a.waiting.length > 0) text = html`<b>Keep the Mac on and online.</b> Still handing out games to ${a.waiting.join(', ')}.`;
  else text = html`<b>You can go offline now.</b> The clients that are online have their games.${left}`;
  return html`<p>${text}</p><button type="button" data-action="come-back">${a.left ? 'I’m back' : 'I’m staying'}</button>`;
}

export const goAwayQuestion = (state) => ({
  title: 'Go offline?', button: 'Hand out the games',
  text: `${state.totals.active_runs === 0 ? 'There is no active run, so start one first if the clients should play meanwhile. ' : ''
  }Every game of the active runs goes to the clients now, up to 24 hours of work each. Wait for the green bar before you close the Mac.`,
});

// ---- Clients

/** What the client is doing, the most important first; the first one picks the marker. */
export function clientStatus(c) {
  const flags = [
    c.updating && 'updating',
    c.draining && 'draining',
    c.memory_paused && 'paused, low memory',
    c.paused && 'paused',
  ].filter(Boolean);
  // What it did when it was last heard from is history once it is gone; `paused` is a setting and stays true
  if (c.state !== 'online') return [c.state, ...(c.paused ? ['paused'] : [])];
  if (c.restarting) return ['restarting', ...flags];
  return flags.length > 0 ? flags : ['online'];
}

/** The status in words: "Off until 22:00, paused". */
export const statusText = (c, now) => sentence(clientStatus(c).map((s) => (s === 'off' && c.off_until ? `off until ${clock(c.off_until, now)}` : s)).join(', '));

const MARKERS = {
  online: 'up', updating: 'busy', restarting: 'busy', draining: 'busy', paused: 'held', 'paused, low memory': 'held',
  lagging: 'leaning', lost: 'fallen', offline: 'away', off: 'away',
};

/** The marker is a meeple: standing while the client is here, leaning when late, on its side when gone. */
export const meeple = (status) => html`<svg class="meeple ${MARKERS[status]}" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a4 4 0 0 0-3.800 5.200C5 8.200 1.500 9.800 1.500 11.600c0 1.500 2.600 1.900 5.300 1.900C6.300 16 4 19 4 20.600 4 21.600 4.700 22 5.700 22h3.500c1 0 1.300-.6 1.600-1.400L12 17.500l1.200 3.100c.3.800.6 1.400 1.600 1.400h3.500c1 0 1.700-.4 1.700-1.400 0-1.600-2.300-4.600-2.800-7.100 2.700 0 5.300-.4 5.300-1.900 0-1.800-3.500-3.400-6.700-4.400A4 4 0 0 0 12 2z"/></svg>`;

/** MB of each part of the memory bar. The RSS sums can exceed what the system calls used (shared pages), so they are cut to it. */
export function memoryParts(m) {
  const used = Math.max(0, m.mem_total_mb - m.mem_avail_mb);
  const php = Math.min(m.php_rss_mb, used);
  const mysql = Math.min(m.mysql_rss_mb ?? 0, used - php);
  return { php, mysql, other: used - php - mysql, free: m.mem_total_mb - used, swap: m.swap_used_mb };
}

function bar(parts, className, label) {
  const shown = parts.filter(([, value]) => value > 0);
  return html`<div class="bar ${className}" role="img" aria-label="${label}">${
    shown.map(([kind, value]) => html`<i class="${kind}" style="flex-grow:${value}"></i>`)}</div>`;
}

function memory(m) {
  const p = memoryParts(m);
  const key = (kind, label, mb) => html`<span><i class="${kind}"></i>${label} ${gb(mb)}</span>`;
  const used = `${gb(m.mem_total_mb - m.mem_avail_mb)} of ${gb(m.mem_total_mb)} GB used`;
  return html`<div class="memory">
    <div class="line"><span>Memory</span><span>${used}, ${gb(m.mem_avail_mb)} available</span></div>
    ${bar(Object.entries(p), 'memory-bar', `Memory: ${used}`)}
    <div class="legend">${key('php', 'PHP', m.php_rss_mb)}${
      m.mysql_rss_mb === null ? html`<span>MySQL not measured</span>` : key('mysql', 'MySQL', m.mysql_rss_mb)}${
      key('other', 'other', p.other)}${m.swap_used_mb > 0 && key('swap', 'swap', m.swap_used_mb)}</div>
  </div>`;
}

function projects(allowed) {
  if (allowed.includes('*')) return 'All projects';
  return allowed.length === 0 ? 'No projects allowed' : allowed.join(', ');
}

const WARNING_SHOWN_MS = 24 * 3600 * 1000;

/** A card of the overview, or the top of the client's own page, which has charts and a log of its own. @param now ms, by the server's clock */
export function client(c, target, now, { isPage = false } = {}) {
  const status = clientStatus(c);
  const isHere = c.state === 'online' || c.state === 'lagging';
  const m = c.metrics;
  const max = c.settings.max_workers;
  const isPlaying = isHere && (c.running > 0 || (m?.workers ?? 0) > 0);
  const fact = (label, value, title = null) => html`<div ${title !== null && html`title="${title}"`}><dt>${label}</dt><dd>${value}</dd></div>`;
  const speed = c.relative_speed === null ? '–' : html`${times(c.relative_speed)} <small>average</small>`;
  // An old warning is no news: the client's log still has it
  const w = c.last_warning !== null && now - Date.parse(c.last_warning.at) < WARNING_SHOWN_MS ? c.last_warning : null;
  const waiting = [c.held > 0 && `${plural(c.held, 'game')} held`, c.spooled > 0 && `${plural(c.spooled, 'result')} not uploaded yet`].filter(Boolean);

  return html`<article class="client ${isHere ? '' : 'gone'}" data-key="client-${c.id}">
    <header>
      ${meeple(status[0])}
      <div>
        ${!isPage && html`<h3><a href="/clients/${c.id}">${c.name}</a></h3>`}
        <p>${c.location !== null && html`${c.location}<br>`}${projects(c.settings.projects)}</p>
      </div>
      <p class="status"><b class="${MARKERS[status[0]]}">${statusText(c, now)}</b><br>${
        c.last_seen === null ? 'never seen' : html`seen ${agoTag(c.last_seen, now)}`}</p>
    </header>
    ${isHere && m !== null && html`<dl class="facts">
      ${fact('Workers', max === null ? html`${m.workers} <small>auto</small>` : html`${m.workers} <small>of ${max}</small>`)}
      ${fact('Speed', isPlaying ? speed : 'idle', 'At the games it is playing now, against the average of the clients that have played that project')}
      ${fact('CPU', m.cpu_pct === null ? '…' : `${Math.round(m.cpu_pct)}%`)}
    </dl>
    ${memory(m)}`}
    ${!isPage && isHere && m !== null && c.sparkline.length > 0 && html`<figure>
      ${sparkline(c.sparkline.map((p) => ({ minute: p.minute, value: p.mem_avail_mb })), {
        now, minutes: SPARKLINE_MIN, max: m.mem_total_mb, floor: (m.mem_total_mb * c.settings.mem_floor_pct) / 100,
        label: 'Available memory over the last 60 minutes',
      })}
      <figcaption>Available memory, last 60 min. Dashed: the ${c.settings.mem_floor_pct}% floor.</figcaption>
    </figure>`}
    ${!isPage && w !== null && html`<p class="last-warning ${w.level}">${agoTag(w.at, now)}: ${w.text}</p>`}
    <footer>${waiting.length > 0 && html`<span>${waiting.join(', ')}</span>`}<span class="${c.on_target ? '' : 'warn'}">${
      c.agent_version === null ? 'No agent version yet' : `Agent ${c.agent_label}`}${c.on_target ? '' : `, target is ${target}`}</span></footer>
  </article>`;
}

export function clients(state, now) {
  if (state.clients.length === 0) {
    return [html`<p class="empty" data-key="none">No clients yet. Enroll this Mac or another computer with <code>botfarm-agent enroll</code>.</p>`];
  }
  return state.clients.map((c) => client(c, state.agent_target_label, now));
}

// ---- Runs

const PARTS = [
  ['pass', 'passed'], ['fail', 'failed'], ['error', 'errors'], ['leased', 'running'], ['pending', 'pending'], ['cancelled', 'cancelled'],
];

function progress(run) {
  const n = run.counts;
  const done = n.pass + n.fail + n.error;
  const label = `${count(done)} of ${plural(run.total, 'game')} played`;
  return html`${bar(PARTS.map(([kind]) => [kind, n[kind]]), 'progress', label)}
    <div class="legend"><b>${label}</b>${PARTS.filter(([kind]) => n[kind] > 0).map(([kind, word]) =>
      html`<span ${kind === 'leased' && html`title="Handed out to clients: being played, or next in line there"`}><i class="${kind}"></i>${count(n[kind])} ${word}</span>`)}</div>`;
}

function runTimes(run, now) {
  if (run.finished_at !== null) {
    const took = run.started_at === null ? '' : ` after ${duration((Date.parse(run.finished_at) - Date.parse(run.started_at)) / 1000)}`;
    return html`<span>Ended ${clock(run.finished_at, now)}${took}</span>`;
  }
  return html`<span>${run.started_at === null ? `Created ${clock(run.created_at, now)}` : `Started ${clock(run.started_at, now)}`}</span>${
    run.eta !== null && html`<span>Done about ${clock(run.eta, now)}, in ${duration((Date.parse(run.eta) - now) / 1000)}</span>`}`;
}

function runSettings(run) {
  const env = Object.entries(run.env).map(([key, value]) => `${key}=${value}`);
  return [
    ...env,
    run.only !== null && `only /${run.only}/`,
    run.clients !== null && `on ${run.clients.join(', ')}`,
    run.priority !== 0 && `priority ${run.priority}`,
    run.offline_hours !== null && `${run.offline_hours} h offline`,
  ].filter(Boolean);
}

function runActions(r) {
  const button = (action, label) => html`<button type="button" data-action="${action}" data-run="${r.id}">${label}</button>`;
  return html`<div class="actions">${
    ['queued', 'running'].includes(r.status) && button('pause', 'Pause')}${r.status === 'paused' && button('resume', 'Resume')}${
    ['queued', 'running', 'paused'].includes(r.status) && button('stop', 'Stop')}${
    // An imported run has no seeds to list again
    r.origin !== 'import' && button('restart-on-current', 'Restart on current code')}</div>`;
}

/** A run's status, code and note, its buttons, progress and times: a row of the overview, or the top of its own page. */
export function run(r, now, { isPage = false } = {}) {
  const settings = runSettings(r);
  return html`<article class="run ${r.status}" data-key="run-${r.id}">
    <header>
      ${!isPage && html`<h3><a href="/runs/${r.id}">${r.id}</a></h3>`}
      <span class="run-status">${sentence(r.status)}</span>
      <code title="The code it plays">${r.code}</code>
      ${r.note !== null && html`<span class="note">${r.note}</span>`}
    </header>
    ${runActions(r)}
    <div class="run-progress">${progress(r)}</div>
    <div class="details">${runTimes(r, now)}${settings.length > 0 && html`<span>${settings.join(', ')}</span>`}</div>
    ${!isPage && (r.by_client.length > 0 || r.clusters.length > 0) && html`<ul class="chips">${
      r.by_client.map((b) => html`<li>${b.client ?? 'imported'} <b>${count(b.pass + b.fail)}</b>${b.fail > 0 && html` <span class="error">${count(b.fail)} failed</span>`}</li>`)}${
      r.clusters.map((c) => html`<li class="cluster"><a href="/clusters/${c.id}">${c.title}</a> <b>${count(c.count)}</b></li>`)}</ul>`}
  </article>`;
}

export function runs(state, now) {
  if (state.runs.length === 0) {
    return [html`<p class="empty" data-key="none">${state.projects.length === 0
      ? html`No projects yet. Register a game’s repo with <code>farm project add &lt;path&gt;</code>, then start a run here.`
      : 'No runs yet. Start one with New run.'}</p>`];
  }
  return state.runs.map((r) => run(r, now));
}

// ---- New failures

export function clusters(list, now) {
  if (list.length === 0) return html`<p class="empty">No clusters got new failures.</p>`;
  return html`<div class="scroll"><table>
    <thead><tr><th>Cluster</th><th>Project</th><th>Status</th><th class="number">New</th><th class="number">All</th><th>Last seen</th></tr></thead>
    <tbody>${list.map((c) => html`<tr><td class="title"><a href="/clusters/${c.id}">${c.title}</a></td><td>${c.project}</td><td>${sentence(c.status)}</td>
      <td class="number">${count(c.new)}</td><td class="number">${count(c.count)}</td><td>${agoTag(c.last_seen, now)}</td></tr>`)}</tbody>
  </table></div>`;
}

// ---- Dialogs

/** The ids of a project's active runs: `farm run --replace` stops every one of them. */
export const activeIds = (all, project) => all.filter((o) => o.project === project && ACTIVE.includes(o.status)).map((o) => o.id);

/** What the dialog asks before an action that can't be taken back; null = the action needs no question. @param active see activeIds */
export function confirmation(action, r, active) {
  const left = r.counts.pending + r.counts.leased;
  if (action === 'stop') {
    return {
      title: `Stop ${r.id}?`, button: 'Stop run',
      text: `${plural(left, 'game')} won’t be played. Results so far are kept. A stopped run can’t be resumed.`,
    };
  }
  if (action === 'restart-on-current') {
    return {
      title: `Restart ${r.id} on the current code?`, button: 'Restart',
      text: `Its ${plural(r.total, 'game')} start again on ${r.project}’s repo as it is now. ${active.length === 0
        ? 'No other run is stopped.' : `This stops ${r.project}’s active runs: ${active.join(', ')}.`}`,
    };
  }
  return null;
}

export const confirmDialog = (c) => html`<form method="dialog">
  <h2 id="confirm-title">${c.title}</h2>
  <p>${c.text}</p>
  <div class="buttons"><button value="">Cancel</button><button class="primary" value="yes">${c.button}</button></div>
</form>`;

/** Inside the form's `#env`; nothing for a project that allows no variables. */
export function envFields(project) {
  if (project === undefined || project.env_allowed.length === 0) return html``;
  return html`<legend>Environment</legend>${project.env_allowed.map((key) => html`<label><code>${key}</code><input name="env.${key}" placeholder="not set" autocomplete="off"></label>`)}`;
}

export function newRunDialog(state) {
  return html`<form>
  <h2 id="new-run-title">New run</h2>
  <label>Project<select name="project" data-action="pick-project">${
    state.projects.map((p) => html`<option value="${p.name}">${p.title ?? p.name}</option>`)}</select></label>
  <label>Seeds<input name="seeds" value="new:100" required autocomplete="off" aria-describedby="seeds-help">
    <small id="seeds-help"><code>new:100</code> picks 100 seeds never played. Or name them: <code>7</code>, <code>1-20</code>, <code>1-3,7</code>.</small></label>
  <label>Only games matching<input name="only" autocomplete="off" placeholder="all games" aria-describedby="only-help">
    <small id="only-help">A regular expression on the game’s name, such as <code>^5p coop</code>.</small></label>
  <fieldset><legend>Clients</legend>
    ${state.clients.map((c) => html`<label class="check"><input type="checkbox" name="clients" value="${c.name}">${c.name}</label>`)}
    <small>Tick none to let any client play it.</small></fieldset>
  <div class="pair">
    <label>Priority<input name="priority" type="number" step="1" value="0" required></label>
    <label>Offline hours<input name="offline_hours" type="number" min="0" step="any" placeholder="none" aria-describedby="offline-help"></label>
  </div>
  <small id="offline-help">Offline hours give each client enough games to go on that long while this Mac sleeps.</small>
  <fieldset id="env">${envFields(state.projects[0])}</fieldset>
  <label>Note<input name="note" autocomplete="off"></label>
  <p class="error" role="alert" hidden></p>
  <div class="buttons"><button type="button" data-action="close">Cancel</button><button class="primary">Start run</button></div>
</form>`;
}

/** The form's fields as `POST /api/ui/runs` takes them; what is left empty is left out. @param form FormData */
export function runRequest(form) {
  const text = (key) => (form.get(key) ?? '').trim();
  const body = { project: text('project'), seeds: text('seeds'), priority: Number(text('priority')) };
  for (const key of ['only', 'note']) {
    if (text(key) !== '') body[key] = text(key);
  }
  if (text('offline_hours') !== '') body.offline_hours = Number(text('offline_hours'));
  if (form.getAll('clients').length > 0) body.clients = form.getAll('clients');
  const env = [...form.keys()].filter((key) => key.startsWith('env.') && text(key) !== '').map((key) => [key.slice(4), text(key)]);
  if (env.length > 0) body.env = Object.fromEntries(env);
  return body;
}

export const sentence = (text) => text.charAt(0).toUpperCase() + text.slice(1);

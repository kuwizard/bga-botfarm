// The client page's parts as HTML, from `/api/ui/clients/<id>`. Pure functions, like views.js.
import { ago, clock, count, gb, mb, plural } from './format.js';
import { html } from './html.js';
import { sentence } from './views.js';

const isHere = (c) => c.state === 'online' || c.state === 'lagging';

// ---- Games being played

export function running(data, now) {
  if (data.running.length === 0) {
    return html`<p class="empty">${isHere(data.client) ? 'None right now.' : `${data.client.name} is ${data.client.state}, so what it plays isn’t known.`}</p>`;
  }
  return html`<div class="scroll"><table>
    <thead><tr><th>Game</th><th>Run</th><th class="number">Started</th><th class="number">Memory</th><th class="number">Process</th></tr></thead>
    <tbody>${data.running.map((r) => html`<tr><td>${r.name ?? `Job ${r.job}`}</td>
      <td>${r.run === null ? 'Not on this server' : html`<a href="/runs/${r.run}">${r.run}</a>`}</td>
      <td class="number"><time datetime="${r.started_at}" data-ago title="${clock(r.started_at, now)}">${ago(r.started_at, now)}</time></td>
      <td class="number">${mb(r.rss_mb)}</td><td class="number">${r.pid}</td></tr>`)}</tbody>
  </table></div>`;
}

// ---- Settings

export function settings(data) {
  const s = data.client.settings;
  const { workers, worker_budget_mb: budget } = data.auto;
  const isAuto = s.max_workers === null;
  const all = s.projects.includes('*');
  const check = (name, value, isOn, label, isOff = false) => html`<label class="check"><input type="checkbox" name="${name}" value="${value}" ${
    isOn && html`checked`} ${isOff && html`disabled`}>${label}</label>`;
  return html`
  <fieldset><legend>Workers</legend>
    <label class="check"><input type="radio" name="workers" value="auto" ${isAuto && html`checked`}>Automatic: ${count(workers)} on this computer</label>
    <div class="choice"><label class="check"><input type="radio" name="workers" value="fixed" ${!isAuto && html`checked`}>At most</label>
      <input class="number-field" name="max_workers" type="number" min="0" step="1" required value="${s.max_workers ?? workers}" aria-label="Most workers"></div>
    <small>Automatic is two per thread, or as many as fit in memory at ${budget} MB each. While memory is short the agent runs fewer, whichever you pick.</small></fieldset>
  <fieldset><legend>Projects</legend>
    ${check('projects', '*', all, 'All, and any added later')}
    ${data.projects.map((p) => check('projects', p.name, all || s.projects.includes(p.name), p.title ?? p.name, all))}</fieldset>
  <div class="pair">
    <label>Memory floor, %<input name="mem_floor_pct" type="number" min="0" max="100" step="1" required value="${s.mem_floor_pct}"></label>
    <label>Offline buffer, minutes<input name="offline_buffer_min" type="number" min="0" step="1" required value="${s.offline_buffer_min}"></label>
  </div>
  <small>Below the floor of available memory it takes no new games. The buffer is how long it can go on playing without the server.</small>
  <fieldset>
    ${check('paused', 'yes', s.paused, 'Paused: takes no new games')}
    ${check('auto_update', 'yes', s.auto_update, 'Updates its agent by itself')}</fieldset>
  <p class="error" role="alert" hidden></p>
  <div class="buttons"><button type="button" data-action="reset" disabled>Undo changes</button><button class="primary" disabled>Save settings</button></div>`;
}

/**
 * What `POST /api/ui/clients/<id>/settings` takes: only what the form changed, so it can't put back
 * what someone else changed meanwhile.
 *
 * @param form FormData @param current the settings the form was drawn from
 */
export function settingsChange(form, current) {
  const projects = form.getAll('projects');
  const wanted = {
    max_workers: form.get('workers') === 'auto' ? null : Number(form.get('max_workers')),
    projects: projects.includes('*') ? ['*'] : projects,
    mem_floor_pct: Number(form.get('mem_floor_pct')),
    offline_buffer_min: Number(form.get('offline_buffer_min')),
    paused: form.has('paused'),
    auto_update: form.has('auto_update'),
  };
  const same = (a, b) => JSON.stringify(Array.isArray(a) ? [...a].sort() : a) === JSON.stringify(Array.isArray(b) ? [...b].sort() : b);
  return Object.fromEntries(Object.entries(wanted).filter(([key, value]) => !same(value, current[key])));
}

/** The toast once they are saved: a client reads them with its next heartbeat. */
export const settingsSaved = (client) => (isHere(client)
  ? `Saved. ${client.name} follows within 5 seconds`
  : `Saved. ${client.name} is ${client.state}, and follows when it is back`);

// ---- Commands

/** What each command is called; `ask` = what it costs, asked before it is sent. */
const COMMANDS = {
  drain: { label: 'Drain' },
  undrain: { label: 'End drain' },
  flush_spool: { label: 'Upload results now' },
  collect_diagnostics: { label: 'Collect diagnostics' },
  purge_workspace: { label: 'Delete workspaces', ask: 'It deletes the game code it has unpacked, and downloads it again when a run needs it.' },
  restart_mysql: { label: 'Restart MySQL', ask: 'The games it is playing now will fail with an error and be played again.' },
  restart_agent: { label: 'Restart agent', ask: 'The games it is playing now start over once it is back.' },
  update_agent: { label: 'Update agent' },
  cancel_jobs: { label: 'Cancel games' }, // the scheduler's own
};

const HINTS = {
  drain: 'Finish the games it holds and take no new ones',
  undrain: 'Take new games again',
  flush_spool: 'Send the results that wait on its disk',
  collect_diagnostics: 'Memory, the biggest processes and the kernel’s journal, as an event below',
  purge_workspace: 'Delete the unpacked game code',
};

export const commandLabel = (kind) => COMMANDS[kind]?.label ?? kind;

export function buttons(data) {
  const { client, agent_target_label: target } = data;
  const button = (kind, label) => html`<button type="button" data-command="${kind}" title="${HINTS[kind] ?? ''}">${label}</button>`;
  return html`${['drain', 'undrain', 'flush_spool', 'collect_diagnostics', 'purge_workspace', 'restart_mysql', 'restart_agent'].map((kind) => button(kind, commandLabel(kind)))}${
    !client.on_target && button('update_agent', `Update agent to ${target}`)}`;
}

/** @returns what the dialog asks before this command, or null = it needs no question */
export function commandQuestion(kind, client) {
  const command = COMMANDS[kind];
  return command.ask === undefined ? null : { title: `${command.label} on ${client.name}?`, text: command.ask, button: command.label };
}

/** The toast once a command is queued. */
export const commandSent = (kind, client) => (isHere(client)
  ? `${commandLabel(kind)}: ${client.name} gets it within 5 seconds`
  : `${commandLabel(kind)}: ${client.name} is ${client.state}, and gets it when it is back`);

function outcome(c) {
  if (c.outcome !== null) return c.outcome === 'done' ? 'Done' : html`<span class="error">${sentence(c.outcome)}</span>`;
  return c.sent_at === null ? 'Waiting for its next heartbeat' : 'Sent, no answer yet';
}

export function commands(data, now) {
  if (data.commands.length === 0) return html`<p class="empty">No command was sent to it yet.</p>`;
  return html`<div class="scroll"><table>
    <thead><tr><th>Command</th><th>Sent</th><th>Answer</th></tr></thead>
    <tbody>${data.commands.map((c) => html`<tr><td>${commandLabel(c.kind)}</td><td>${clock(c.created_at, now)}</td><td class="wrap">${outcome(c)}</td></tr>`)}</tbody>
  </table></div>`;
}

// ---- Events

const NO_EVENTS = { info: 'No events yet.', warn: 'No warnings or errors.', error: 'No errors.' };

/** @param level the filter @param limit how many the server sends at most */
export function events(list, level, now, limit = 100) {
  if (list.length === 0) return html`<p class="empty">${NO_EVENTS[level]}</p>`;
  return html`<ul class="events">${list.map((e) => html`<li class="${e.level}"><small>${clock(e.at, now)}, ${
    e.level === 'info' ? '' : html`<b>${e.level === 'warn' ? 'warning' : 'error'}</b>, `}${e.kind}</small>${
    e.text.includes('\n') ? html`<pre>${e.text}</pre>` : html`<br>${e.text}`}</li>`)}</ul>
  ${list.length >= limit && html`<p class="hint">The latest ${limit}. The server keeps 30 days.</p>`}`;
}

// ---- The computer

const SYSTEMS = { linux: 'Linux', darwin: 'macOS' };

export function computer(data, now) {
  const { info, client } = data;
  const row = (label, value) => html`<div><dt>${label}</dt><dd>${value ?? 'Unknown'}</dd></div>`;
  const m = client.metrics;
  const host = m?.host ?? null;
  return html`<div class="panel"><div class="command"><code id="command">ssh ${info.user !== undefined && `${info.user}@`}${client.name}</code><button type="button" data-action="copy">Copy command</button></div>
  <p class="hint">Works from any computer on your tailnet, once both are on Tailscale.${
    info.user === undefined && ' This agent hasn’t said which user it runs as: put user@ before the name if yours is another.'}</p>
  <dl class="computer">
    ${row('System', info.os && `${SYSTEMS[info.os] ?? info.os}${info.wsl ? ' in WSL' : ''}, ${info.arch}`)}
    ${row('Host name', info.hostname)}
    ${row('Processor', info.threads && `${plural(info.cpus, 'core')}, ${plural(info.threads, 'thread')}`)}
    ${row('Memory', info.mem_total_mb && `${gb(info.mem_total_mb)} GB`)}
    ${host !== null && row('Windows memory', `${gb(host.mem_avail_mb)} of ${gb(host.mem_total_mb)} GB available`)}
    ${m !== null && row('Free disk', `${gb(m.disk_free_mb)} GB`)}
    ${row('PHP', info.php_version)}
    ${row('MySQL', info.mysql_version ?? 'Not found by the agent')}
    ${row('Enrolled', clock(info.enrolled_at, now))}
  </dl></div>`;
}

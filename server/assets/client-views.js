// The client page's parts as HTML, from `/api/ui/clients/<id>`. Pure functions, like views.js.
import { ago, clock, count, duration, gb, mb, plural } from './format.js';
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

const ZONE = Intl.DateTimeFormat().resolvedOptions().timeZone;
const DEFAULT_OFF_AFTER = 15;
const POWER = [['', 'Not offered: it stays on'], ['off', 'Switches off'], ['sleep', 'Sleeps']];

export function settings(data) {
  const { power } = data.info;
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
  <fieldset><legend>When you switch it off from here</legend>
    ${power === 'ready' || s.power_off !== null
      ? POWER.map(([value, label]) => html`<label class="check"><input type="radio" name="power_off" value="${value}" ${(s.power_off ?? '') === value && html`checked`}>${label}</label>`)
      : ''}
    <small>${power === 'ready'
      ? 'Its own clock starts it again. Pick only what has worked on this computer: not every clock can start it from off.'
      : power === undefined ? 'It can’t be switched off from here: the installer hasn’t allowed it on this computer.' : `It can’t be switched off from here: ${power}.`}</small></fieldset>
  ${(power === 'ready' || s.off_after_min !== null) && html`<fieldset><legend>When it has nothing to play</legend>
    <div class="choice">${check('auto_off', 'yes', s.off_after_min !== null, 'Switches itself off after')}
      <input class="number-field" name="off_after_min" type="number" min="1" step="1" required value="${s.off_after_min ?? DEFAULT_OFF_AFTER}" aria-label="Idle minutes"> minutes</div>
    <label>On again at<input name="starts" type="text" placeholder="08:00, 22:00" value="${s.starts ?? ''}" autocomplete="off"></label>
    <small>Times of the day${s.starts !== null && s.starts_zone !== ZONE && ` (these are in ${s.starts_zone})`}, or “every 6 h”. After each start it stays on for at least 30 minutes, and while someone is logged in there.</small></fieldset>`}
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
    // Not in the form of a computer that can't
    power_off: form.has('power_off') ? form.get('power_off') || null : current.power_off,
    off_after_min: form.has('auto_off') ? Number(form.get('off_after_min')) : null,
    starts: form.has('starts') ? form.get('starts').trim() || null : current.starts,
  };
  // The times are typed as this computer's
  wanted.starts_zone = wanted.starts === current.starts ? current.starts_zone : ZONE;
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
  power_off: { label: 'Switch off' },
  cancel_jobs: { label: 'Cancel games' }, // the scheduler's own
};

const HINTS = {
  drain: 'Finish the games it holds and take no new ones',
  undrain: 'Take new games again; also cancels a Switch off that waits for games',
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

/** The field and button of `power_off`; nothing for a client that isn't here, can't do it or is set to stay on. */
export function powerForm({ client, info }) {
  if (!isHere(client) || info.power !== 'ready' || client.settings.power_off === null) return '';
  return html`<label>Off until <input type="time" name="until" required></label><button>Switch off</button>`;
}

/** What a client that switches itself off will do; nothing for the others. */
export function powerNote({ client, auto_off: plan }, now) {
  if (!plan || client.state === 'off') return '';
  return html`<p class="hint">${plan.off_at !== null
    ? `Switches itself off at ${clock(plan.off_at, now)} if nothing comes, until ${clock(plan.next_start, now)}.`
    : `Stays on: ${plan.stays_on}.`}</p>`;
}

/** As the server's ClientService::MIN_OFF_S */
const MIN_OFF_MS = 3 * 60_000;

/** @param time "22:00", this computer's zone @returns the next time it is that, in UTC as the server takes it */
export function nextTime(time, now) {
  const [hours, minutes] = time.split(':').map(Number);
  const at = new Date(now);
  at.setHours(hours, minutes, 0, 0);
  if (at.getTime() <= now) at.setDate(at.getDate() + 1);
  return at.toISOString().replace('.000Z', 'Z');
}

/** @returns why it can't be off until then, or null. Said, never moved to tomorrow: that once switched three laptops off for a day */
export const powerRefusal = (until, now) => (Date.parse(until) - now < MIN_OFF_MS
  ? `${clock(until, now)} is less than 3 minutes away. Pick a later time` : null);

export const powerQuestion = (client, until, now) => ({
  title: `Switch ${client.name} off for ${duration((Date.parse(until) - now) / 1000)}?`,
  text: `Until ${new Date(until).getDate() === new Date(now).getDate() ? 'today' : 'tomorrow'}, ${clock(until, now)}. ${client.held > 0 ? `It finishes the ${plural(client.held, 'game')} it holds first. ` : ''}${
    client.settings.power_off === 'sleep' ? 'Then it sleeps, and its clock wakes it.' : 'Then it switches off, and its clock starts it.'
  } Until then only its power button can bring it back.`,
  button: 'Switch off',
});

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

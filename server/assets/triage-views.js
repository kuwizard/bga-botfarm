// The failure pages' parts as HTML: the list of clusters, one cluster, one failure. Pure functions, like views.js.
import { clock, count, gameTime, plural } from './format.js';
import { html } from './html.js';
import { firstLine, markdown } from './markdown.js';
import { agoTag, sentence } from './views.js';

export const STATUSES = ['new', 'investigating', 'fix-pending', 'fixed', 'regressed', 'wontfix', 'flaky'];
const NAMES = { 'fix-pending': 'Fix pending', wontfix: 'Won’t fix' };
export const statusName = (status) => NAMES[status] ?? sentence(status);
const badge = (status) => html`<b class="state ${status}">${statusName(status)}</b>`;
const option = (value, label, isPicked, isOff = false) =>
  html`<option value="${value}" ${isPicked && html`selected`} ${isOff && html`disabled`}>${label}</option>`;

// ---- The list

/** What the status filter offers besides each status: its value is the statuses themselves, as in `?status=`. */
const GROUPS = [['', 'All'], ['new,regressed', 'New or regressed'], ['new,investigating,fix-pending,regressed', 'Not settled']];

const ofProject = (data, project) => data.clusters.filter((c) => project === '' || c.project === project);
const withStatus = (list, status) => list.filter((c) => status === '' || status.split(',').includes(c.status));

export function filters(data, { project, status }) {
  const list = ofProject(data, project);
  const label = (value, name) => `${name} (${count(withStatus(list, value).length)})`;
  const known = [...GROUPS.map(([value]) => value), ...STATUSES];
  return html`<label class="filter">Project <select name="project">${option('', 'All', project === '')}${
    data.projects.map((p) => option(p.name, p.title ?? p.name, p.name === project))}</select></label>
  <label class="filter">Status <select name="status">${GROUPS.map(([value, name]) => option(value, label(value, name), value === status))}${
    STATUSES.map((s) => option(s, label(s, statusName(s)), s === status))}${
    // Typed into the address
    !known.includes(status) && option(status, label(status, status), true)}</select></label>`;
}

const CODES_SHOWN = 3;

function codes(list) {
  const rest = list.length - CODES_SHOWN;
  return html`${list.slice(0, CODES_SHOWN).map((c) => html`<code>${c.code ?? 'unknown'}</code><br>`)}${rest > 0 && html`<small>and ${plural(rest, 'older one')}</small>`}`;
}

/** @param now ms, by the server's clock */
export function list(data, filter, now) {
  const shown = withStatus(ofProject(data, filter.project), filter.status);
  if (data.clusters.length === 0) return html`<p class="empty">No failures yet. When a game fails, it shows up here with the others like it.</p>`;
  if (shown.length === 0) return html`<p class="empty">No clusters like that. Pick another status or project.</p>`;
  const withProject = filter.project === '' && data.projects.length > 1;
  const current = Object.fromEntries(data.projects.map((p) => [p.name, p.current_code]));
  return html`<div class="scroll"><table>
    <thead><tr><th>Status</th><th>Cluster</th>${withProject && html`<th>Project</th>`}<th class="number">Last 7 days</th><th class="number">All</th>
      <th class="number" title="The code of the project’s newest run">Current code</th><th class="number">Old code</th><th>Codes</th><th>Seen</th></tr></thead>
    <tbody>${shown.map((c) => html`<tr><td>${badge(c.status)}</td>
      <td class="title"><a href="/clusters/${c.id}">${c.title}</a>${c.last_note !== null && html`<br><small>${sentence(c.last_note.author)}: ${firstLine(c.last_note.body)}</small>`}</td>
      ${withProject && html`<td>${c.project}</td>`}
      <td class="number">${count(c.last_7_days)}</td><td class="number">${count(c.count)}</td>
      <td class="number ${c.on_current > 0 && 'error'}" title="${current[c.project]}">${count(c.on_current)}</td><td class="number">${count(c.count - c.on_current)}</td>
      <td>${codes(c.codes)}</td>
      <td>${seen(c, now)}</td></tr>`)}</tbody>
  </table></div>`;
}

const seen = (c, now) => c.last_seen !== null && html`${agoTag(c.last_seen, now)}<br><small>first ${clock(c.first_seen, now)}</small>`;

// ---- One cluster

export function header(data, now) {
  const c = data.cluster;
  return html`<h2>${c.title}</h2>
  <p>${badge(c.status)} ${c.fixed_in_commit !== null && html`${c.status === 'fixed' ? 'in' : 'after a fix in'} <code>${c.fixed_in_commit.slice(0, 10)}</code>${
    c.fixed_at !== null && `, ${clock(c.fixed_at, now)}`}`}</p>
  <p>${plural(c.count, 'failure')}, ${count(c.last_7_days)} in the last 7 days${data.current_code !== null && html`, ${
    count(data.on_current)} on the current code <code>${data.current_code}</code>`}.${
    c.last_seen !== null && html` Last seen ${agoTag(c.last_seen, now)}, first ${clock(c.first_seen, now)}.`}</p>
  ${c.merged_from.length > 0 && html`<p>Merged into it: ${c.merged_from.map((id, i) => html`${i > 0 && ', '}<a href="/clusters/${id}">cluster ${id}</a>`)}.</p>`}
  ${c.merged_into !== null && html`<p class="problem">This cluster was merged into <a href="/clusters/${c.merged_into}">cluster ${c.merged_into}</a>, which has its failures and notes. Work on that one.</p>`}`;
}

export function statusForm(c) {
  const isFixed = c.status === 'fixed';
  return html`<label>Status<select name="status">${STATUSES.map((s) =>
    option(s, statusName(s), s === c.status, s === 'regressed' && c.fixed_in_commit === null))}</select></label>
  <label id="fixed-in" ${!isFixed && html`hidden`}>Fixed in commit<input name="fixed_in" value="${isFixed && c.fixed_in_commit}" autocomplete="off" spellcheck="false">
    <small>A hash, a branch or <code>HEAD</code>. A later failure on code that has it makes the cluster regressed.</small></label>
  <p class="error" role="alert" hidden></p>
  <div class="buttons"><button class="primary" disabled>Save status</button></div>`;
}

/** What `POST …/status` takes, or null when the form says what the cluster has already. @param form FormData */
export function statusChange(form, c) {
  const status = form.get('status');
  if (status !== 'fixed') return status === c.status ? null : { status };
  const commit = (form.get('fixed_in') ?? '').trim();
  return commit === '' || (c.status === 'fixed' && commit === c.fixed_in_commit) ? null : { status, fixed_in: commit };
}

function link(l) {
  if (l.kind === 'bug') return html`<a href="https://boardgamearena.com/bug?id=${l.ref}">BGA bug ${l.ref}</a>`;
  if (l.kind === 'cluster') return html`<a href="/clusters/${l.ref}">Cluster ${l.ref}</a>`;
  return html`Commit <code title="${l.ref}">${l.ref.slice(0, 10)}</code>`;
}

export function links(c) {
  if (c.links.length === 0) return html`<p class="empty">No links yet.</p>`;
  return html`<ul class="links">${c.links.map((l) => html`<li><span>${link(l)}</span>${c.merged_into === null && html`
    <button type="button" data-action="unlink" data-kind="${l.kind}" data-ref="${l.ref}" aria-label="Remove the link to ${l.kind} ${l.ref}">Remove</button>`}</li>`)}</ul>`;
}

export function mergeForm(others) {
  if (others.length === 0) return html`<p class="empty">The project has no other cluster.</p>`;
  return html`<label>Merge into<select name="into" required>${option('', 'Pick a cluster', true)}${
    others.map((c) => option(c.id, `${c.id}, ${statusName(c.status).toLowerCase()}: ${c.title}`, false))}</select></label>
  <div class="buttons"><button>Merge</button></div>`;
}

export const mergeQuestion = (c, into) => ({
  title: `Merge cluster ${c.id} into ${into.id}?`, button: 'Merge',
  text: `Its ${plural(c.count, 'failure')} and any new ones like them go to “${into.title}”, which stays ${statusName(into.status).toLowerCase()}.`,
});

export const splitQuestion = (c, n) => ({
  title: `Move ${plural(n, 'failure')} to a new cluster?`, button: 'Split',
  text: `New failures like ${n === 1 ? 'it' : 'them'} will go to the new cluster too, not to cluster ${c.id}.`,
});

export function notes(c, now) {
  if (c.notes.length === 0) return [html`<p class="empty" data-key="none">No notes yet.</p>`];
  return c.notes.map((n) => html`<article class="note" data-key="note-${n.id}">
    <header><b>${sentence(n.author)}</b> <small>${clock(n.at, now)}${n.cluster !== c.id && `, on cluster ${n.cluster}`}</small>${c.merged_into === null && html`
      <button type="button" data-action="delete-note" data-note="${n.id}">Delete</button>`}</header>
    <div class="markdown">${markdown(n.body)}</div>
  </article>`);
}

export const deleteNoteQuestion = (note) => ({
  title: `Delete ${sentence(note.author)}’s note?`, button: 'Delete note',
  text: `“${firstLine(note.body)}” is deleted for good. This can’t be undone.`,
});

const BARS_SHOWN = 12;

/** A bar per code, the latest first. */
export function codeBars(data) {
  const all = data.cluster.codes;
  if (all.length === 0) return html`<p class="empty">No failures here.</p>`;
  const top = Math.max(...all.map((c) => c.count));
  const row = (c) => html`<li><code>${c.code ?? 'unknown'}</code><span class="bar"><i class="fail" style="flex:0 0 ${((100 * c.count) / top).toFixed(1)}%"></i></span>
    <span class="number">${count(c.count)}</span><small>${c.code !== null && c.code === data.current_code && 'current'}</small></li>`;
  const older = all.slice(BARS_SHOWN);
  return html`<ol class="code-bars">${all.slice(0, BARS_SHOWN).map(row)}</ol>${older.length > 0 && html`
  <details><summary>${plural(older.length, 'older code')}</summary><ol class="code-bars">${older.map(row)}</ol></details>`}`;
}

export function members(data, now) {
  const { cluster: c, members: list } = data;
  if (list.length === 0) return html`<p class="empty">No failures here.</p>`;
  // One failure can't be split, and a merged cluster has none
  const canSplit = c.merged_into === null && c.count > 1;
  return html`<div class="scroll members"><table>
    <thead><tr>${canSplit && html`<th><span class="hidden-label">Pick</span></th>`}<th>Game</th><th class="number">Seed</th><th>Code</th><th>Client</th><th>When</th></tr></thead>
    <tbody>${list.map((f) => html`<tr>${canSplit && html`<td><input type="checkbox" name="failure" value="${f.id}" aria-label="Pick failure ${f.id}, ${f.name}"></td>`}
      <td><a href="/failures/${f.id}">${f.name}</a></td><td class="number">${f.seed}</td><td><code>${f.code ?? 'unknown'}</code></td><td>${f.client ?? '–'}</td><td>${clock(f.at, now)}</td></tr>`)}</tbody>
  </table></div>
  ${list.length < c.count && html`<p class="hint">The latest ${count(list.length)} of ${count(c.count)}. <button type="button" data-action="more">Show more</button></p>`}`;
}

// ---- One failure

export function facts(data, now) {
  const f = data.failure;
  const env = Object.entries(f.env ?? {});
  const row = (label, value) => value !== null && value !== undefined && html`<div><dt>${label}</dt><dd>${value}</dd></div>`;
  return html`<h2>${f.class !== null && `${f.class}: `}${f.message ?? 'No message'}</h2>
  <p>${data.cluster === null ? 'In no cluster' : html`${badge(data.cluster.status)} <a href="/clusters/${data.cluster.id}">Cluster ${data.cluster.id}</a>: ${data.cluster.title}`}</p>
  <dl class="computer">
    ${row('Game', f.name)}
    ${row('Seed', f.seed)}
    ${row('Failed at move', f.move)}
    ${row('In the game’s code', f.frame !== null ? html`<code>${f.frame}</code>` : null)}
    ${row('Rule', f.check)}
    ${row('Code', html`<code>${f.code ?? 'unknown'}</code>`)}
    ${row('Run', f.run !== null ? html`<a href="/runs/${f.run}">${f.run}</a>` : 'Unknown')}
    ${row('Client', f.client ?? (f.source === 'import' ? 'Imported' : 'Unknown'))}
    ${row('When', clock(f.at, now))}
    ${row('Game length', f.duration_ms !== null ? gameTime(f.duration_ms) : null)}
    ${env.length > 0 && row('Environment', env.map(([key, value]) => html`<code>${key}=${value}</code> `))}
  </dl>`;
}

export function replay(data) {
  const f = data.failure;
  if (data.replay === null) return html`<p class="empty">${f.project}’s botfarm.json has no <code>replay</code> command.</p>`;
  return html`<div class="command"><code id="command">${data.replay}</code><button type="button" data-action="copy">Copy command</button></div>
  <p class="hint">Run it in ${f.project}’s repo. It plays the code that is there then${f.code !== null && html`; the game failed on <code>${f.code}</code>`}.${
    f.source === 'import' && ' The game was imported, so an environment it may have had isn’t in the command.'}</p>`;
}

/** @param list see sections(); the message is open, the long parts are closed */
export const text = (list) => list.map((s) => html`<details class="group" data-section="${s.key}" ${s.key === 'message' && html`open`}>
  <summary><b>${s.title}</b> <small>${plural(s.body.split('\n').length, 'line')}</small> <small data-matches></small></summary>
  <pre></pre>
</details>`);

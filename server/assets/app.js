// The overview page: polls the state every 2 s, redraws what changed, and sends the buttons' actions.
import { fetchState, post } from './api.js';
import { ago, plural } from './format.js';
import * as views from './views.js';

const POLL_MS = 2000;
const TOAST_MS = 6000;

const $ = (id) => document.getElementById(id);

let state = null;
let etag = '';
/** The server's clock minus this computer's, ms: a phone's clock may be off. */
let skew = 0;
let lastAnswer = null;
/** Runs with an action on its way: their buttons are off until it is answered. */
const busy = new Set();

const now = () => Date.now() + skew;

// ---- Drawing

/** What each element showed last, so an unchanged part is left alone (focus, selection, scrolling). */
const drawn = new WeakMap();

function draw(element, content) {
  const text = String(content);
  if (drawn.get(element) === text) return;
  element.innerHTML = text;
  drawn.set(element, text);
}

/** Draws a list whose items carry `data-key`, replacing only the items that changed. */
function drawList(container, items) {
  const old = new Map([...container.children].map((child) => [child.dataset.key, child]));
  const next = items.map((item) => {
    const text = String(item);
    const holder = document.createElement('template');
    holder.innerHTML = text;
    const fresh = holder.content.firstElementChild;
    const known = old.get(fresh.dataset.key);
    if (known !== undefined && drawn.get(known) === text) return known;
    drawn.set(fresh, text);
    return fresh;
  });
  if (next.length === container.children.length && next.every((child, i) => child === container.children[i])) return;

  const focused = container.contains(document.activeElement) ? document.activeElement : null;
  const key = focused?.closest('[data-key]')?.dataset.key;
  // Moving a node drops its focus, so the ones that stay in place aren't touched
  next.forEach((child, i) => {
    const current = container.children[i];
    if (current === child) return;
    if (current !== undefined && current.dataset.key === child.dataset.key) current.replaceWith(child);
    else container.insertBefore(child, current ?? null);
  });
  while (container.children.length > next.length) container.lastElementChild.remove();
  if (focused !== null && !focused.isConnected) {
    const item = next.find((child) => child.dataset.key === key);
    (focused.dataset.action === undefined ? item?.querySelector('h3 a') : item?.querySelector(`[data-action="${focused.dataset.action}"]`))?.focus();
  }
}

function render() {
  const at = Date.parse(state.server.time);
  draw($('totals'), views.totals(state));
  draw($('sync'), views.lastSync(state.last_sync, at));
  drawList($('clients'), views.clients(state, at));
  drawList($('runs'), views.runs(state, at));
  draw($('clusters'), views.clusters(state.new_clusters, at));
  document.querySelector('[data-action="new-run"]').disabled = state.projects.length === 0;
  markBusy();
  tick();
}

function markBusy() {
  for (const button of document.querySelectorAll('button[data-run]')) button.disabled = busy.has(button.dataset.run);
}

/** "3 s ago" goes on counting while nothing else changes. */
function tick() {
  for (const time of document.querySelectorAll('time[data-ago]')) time.textContent = ago(time.dateTime, now());
}

// ---- Polling

let timer = null;
let polling = null;

/** One poll at a time; a call during one waits for it and then asks again, so an action's effect is seen. */
async function poll() {
  clearTimeout(timer);
  while (polling !== null) await polling;
  polling = pollOnce();
  await polling;
  polling = null;
  clearTimeout(timer);
  if (!document.hidden) timer = setTimeout(poll, POLL_MS);
}

async function pollOnce() {
  try {
    const answer = await fetchState(etag);
    lastAnswer = Date.now();
    if (answer !== null) {
      skew = Date.parse(answer.state.server.time) - Date.now();
      state = answer.state;
      render();
      etag = answer.etag; // after render: a state that couldn't be drawn is asked for again
    }
    $('problem').hidden = true;
  } catch (e) {
    console.error(e);
    const since = lastAnswer === null ? '' : ` Last answer ${ago(new Date(lastAnswer).toISOString(), Date.now())}; what you see is from then.`;
    $('problem').textContent = `Can’t update from the server: ${e.message}.${since} Trying again every ${POLL_MS / 1000} s.`;
    $('problem').hidden = false;
  }
}

// ---- Actions

let toastTimer = null;

function toast(text, isError = false) {
  clearTimeout(toastTimer);
  $('toast').textContent = text;
  $('toast').classList.toggle('error', isError);
  $('toast').hidden = false;
  toastTimer = setTimeout(() => { $('toast').hidden = true; }, isError ? 2 * TOAST_MS : TOAST_MS);
}

const created = (r) => `Started ${r.run}: ${plural(r.games, 'game')} on ${r.code}`;

const DONE = {
  stop: (r) => (r.status === 'stopping' ? `Stopping ${r.run}: clients are ending their games` : `Stopped ${r.run}`),
  pause: (r) => `Paused ${r.run}. Games already with clients finish`,
  resume: (r) => `Resumed ${r.run}`,
  'restart-on-current': created,
};

async function runAction(action, id) {
  const run = state.runs.find((r) => r.id === id);
  if (run === undefined) return;
  const question = views.confirmation(action, run, state.runs);
  if (question !== null && !(await confirmed(question))) return;
  busy.add(id);
  markBusy();
  if (action === 'restart-on-current') toast(`Bundling ${run.project}’s current code…`);
  try {
    toast(DONE[action](await post(`runs/${id}/${action}`)));
  } catch (e) {
    toast(e.message, true);
  }
  await poll();
  busy.delete(id);
  markBusy();
}

function confirmed(question) {
  const dialog = $('confirm');
  dialog.innerHTML = String(views.confirmDialog(question));
  dialog.returnValue = '';
  dialog.showModal();
  return new Promise((resolve) => {
    dialog.addEventListener('close', () => resolve(dialog.returnValue === 'yes'), { once: true });
  });
}

async function sync(button) {
  button.disabled = true;
  try {
    const { export: done } = await post('sync');
    toast(`Synced: ${plural(done.lines, 'result')} exported`);
  } catch (e) {
    toast(e.message, true);
  }
  await poll();
  button.disabled = false;
}

function openNewRun() {
  $('new-run').innerHTML = String(views.newRunDialog(state));
  $('new-run').showModal();
}

async function createRun(form) {
  const button = form.querySelector('button.primary');
  const error = form.querySelector('[role="alert"]');
  const body = views.runRequest(new FormData(form));
  error.hidden = true;
  button.disabled = true;
  button.textContent = 'Bundling the code…';
  try {
    const run = await post('runs', body);
    if (form.isConnected) $('new-run').close();
    toast(created(run));
    await poll();
  } catch (e) {
    error.textContent = e.message;
    error.hidden = false;
    if (!$('new-run').open) toast(e.message, true); // closed while it was bundling
  }
  button.disabled = false;
  button.textContent = 'Start run';
}

document.addEventListener('click', (event) => {
  const button = event.target.closest('button[data-action]');
  if (button === null || state === null) return;
  const { action, run } = button.dataset;
  if (run !== undefined) runAction(action, run);
  else if (action === 'sync') sync(button);
  else if (action === 'new-run') openNewRun();
  else if (action === 'close') button.closest('dialog').close();
});

$('new-run').addEventListener('change', (event) => {
  if (event.target.name !== 'project') return;
  const project = state.projects.find((p) => p.name === event.target.value);
  $('env').innerHTML = String(views.envFields(project));
});

$('new-run').addEventListener('submit', (event) => {
  event.preventDefault();
  createRun(event.target);
});

document.addEventListener('visibilitychange', () => {
  if (!document.hidden) poll();
});
setInterval(tick, 1000);
poll();

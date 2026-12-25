// The overview page: draws the state, and sends the buttons' actions.
import { fetchState, post } from './api.js';
import { plural } from './format.js';
import { $, confirmed, created, draw, drawList, poll, runAction, start, toast } from './page.js';
import * as views from './views.js';

let state = null;

function render(data) {
  state = data;
  const at = Date.parse(state.server.time);
  draw($('totals'), views.totals(state));
  draw($('sync'), views.lastSync(state.last_sync, at));
  $('away').hidden = state.away === null;
  $('away').classList.toggle('ready', state.away !== null && views.isReady(state.away));
  draw($('away'), state.away === null ? '' : views.away(state.away));
  document.querySelector('[data-action="go-away"]').disabled = state.away !== null;
  drawList($('clients'), views.clients(state, at));
  drawList($('runs'), views.runs(state, at));
  draw($('clusters'), views.clusters(state.new_clusters, at));
  document.querySelector('[data-action="new-run"]').disabled = state.projects.length === 0;
}

function actOn(action, id) {
  const run = state.runs.find((r) => r.id === id);
  if (run !== undefined) runAction(action, run, views.activeIds(state.runs, run.project));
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

async function setAway(on) {
  if (on && !(await confirmed(views.goAwayQuestion(state)))) return;
  try {
    await post('away', { on });
  } catch (e) {
    toast(e.message, true);
  }
  await poll();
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
  if (run !== undefined) actOn(action, run);
  else if (action === 'sync') sync(button);
  else if (action === 'go-away') setAway(true);
  else if (action === 'come-back') setAway(false);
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

start(fetchState, render);

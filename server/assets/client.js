// The client page: polls one client, redraws what changed, saves its settings and sends it commands.
import { fetchClient, fetchMetrics, post } from './api.js';
import * as charts from './charts.js';
import * as parts from './client-views.js';
import { clock } from './format.js';
import { $, confirmed, copy, draw, poll, start, toast } from './page.js';
import { client as card } from './views.js';

const id = document.querySelector('main').dataset.client;

let data = null;
/** The settings the form shows: what a change is compared with. */
let shown = null;
let isEdited = false;

function render(fresh) {
  data = fresh;
  const at = Date.parse(data.server.time);
  $('name').textContent = data.client.name;
  document.title = `${data.client.name}, Botfarm`;
  draw($('client'), card(data.client, data.agent_target_label, at, { isPage: true }));
  draw($('running'), parts.running(data, at));
  if (!isEdited) drawSettings();
  draw($('buttons'), parts.buttons(data));
  draw($('power'), parts.powerForm(data));
  draw($('power-note'), parts.powerNote(data, at));
  draw($('commands'), parts.commands(data, at));
  draw($('events'), parts.events(data.events, $('level').value, at));
  draw($('computer'), parts.computer(data, at));
  $('details').hidden = false;
  loadMetrics(Math.floor(at / 60000));
}

// ---- Charts

let prepared = null;
let loadedMinute = null;
/** The minute the pointer or the arrow keys are on; null = the latest. */
let picked = null;

/** Once a minute: that is when there is a new one. */
async function loadMetrics(minute) {
  if (minute === loadedMinute) return;
  const before = loadedMinute;
  loadedMinute = minute;
  try {
    const { data: metrics } = await fetchMetrics(id);
    prepared = charts.prepare(metrics, data.client);
    draw($('charts'), charts.charts(prepared));
    draw($('hourly'), charts.hourly(metrics));
    point();
  } catch (e) {
    console.error(e); // the poll says when the server is gone; the next one tries this again
    loadedMinute = before;
  }
}

/** Shows every chart's value at the picked minute, or the latest one. */
function point() {
  if (prepared === null || prepared.minutes.length === 0) return;
  const i = picked === null ? prepared.minutes.length - 1 : charts.nearest(prepared.minutes, picked);
  const minute = prepared.minutes[i];
  const time = clock(new Date(minute * 60000).toISOString(), prepared.to * 60000);
  for (const chart of prepared.charts) {
    const figure = $('charts').querySelector(`[data-chart="${chart.key}"]`);
    const value = chart.values[i] === null ? 'not measured' : chart.show(chart.values[i]);
    const number = document.createElement('b');
    number.textContent = value;
    figure.querySelector('[data-readout]').replaceChildren(number, ` at ${time}`);
    const plot = figure.querySelector('.plot');
    plot.setAttribute('aria-valuenow', minute);
    plot.setAttribute('aria-valuetext', `${value} at ${time}`);
    const cursor = figure.querySelector('.cursor');
    cursor.hidden = picked === null;
    cursor.style.left = `${(100 * (minute - prepared.from)) / (prepared.to - prepared.from)}%`;
  }
}

function pick(minute) {
  picked = minute;
  point();
}

const followPointer = (event) => {
  const plot = event.target.closest('.plot');
  if (plot === null || prepared === null) return;
  const box = plot.getBoundingClientRect();
  pick(prepared.from + ((event.clientX - box.left) / box.width) * (prepared.to - prepared.from));
};
$('charts').addEventListener('pointermove', followPointer);
$('charts').addEventListener('pointerdown', followPointer);
$('charts').addEventListener('pointerleave', (event) => {
  if (event.pointerType === 'mouse') pick(null); // a finger that lifts leaves what it pointed at
});
$('charts').addEventListener('focusout', () => pick(null));
$('charts').addEventListener('keydown', (event) => {
  const step = { ArrowLeft: -1, ArrowRight: 1, PageDown: -60, PageUp: 60 }[event.key];
  if (step === undefined || prepared === null || !event.target.matches('.plot')) return;
  event.preventDefault();
  const { minutes } = prepared;
  const at = picked === null ? minutes.length - 1 : charts.nearest(minutes, picked);
  pick(minutes[Math.min(Math.max(at + step, 0), minutes.length - 1)]);
});

// ---- Settings

const form = $('settings');

function drawSettings() {
  shown = data.client.settings;
  draw(form, parts.settings(data));
}

function setEdited(is) {
  isEdited = is;
  for (const button of form.querySelectorAll('.buttons button')) button.disabled = !is;
}

/** As the server has them now, whatever was typed. */
function resetSettings() {
  form.reset();
  for (const box of form.querySelectorAll('[name="projects"]:not([value="*"])')) box.disabled = shown.projects.includes('*');
  form.querySelector('[role="alert"]').hidden = true;
  setEdited(false);
  drawSettings();
}

form.addEventListener('input', (event) => {
  if (['off_after_min', 'starts'].includes(event.target.name)) form.querySelector('[name="auto_off"]').checked = true;
  if (event.target.name === 'max_workers') form.querySelector('[value="fixed"]').checked = true;
  if (event.target.value === '*') {
    for (const box of form.querySelectorAll('[name="projects"]:not([value="*"])')) box.disabled = event.target.checked;
  }
  setEdited(Object.keys(parts.settingsChange(new FormData(form), shown)).length > 0);
});

form.addEventListener('submit', async (event) => {
  event.preventDefault();
  const error = form.querySelector('[role="alert"]');
  const button = form.querySelector('button.primary');
  error.hidden = true;
  button.disabled = true;
  try {
    const { settings } = await post(`clients/${id}/settings`, parts.settingsChange(new FormData(form), shown));
    data.client.settings = settings;
    draw(form, ''); // what was typed is no part of the text draw() compares, so it is drawn anew
    setEdited(false);
    drawSettings();
    toast(parts.settingsSaved(data.client));
    await poll();
  } catch (e) {
    error.textContent = e.message;
    error.hidden = false;
    button.disabled = false;
  }
});

// ---- Commands and the rest

async function send(button) {
  const kind = button.dataset.command;
  const question = parts.commandQuestion(kind, data.client);
  if (question !== null && !(await confirmed(question))) return;
  button.disabled = true;
  try {
    await (kind === 'update_agent' ? post(`clients/${id}/update`) : post(`clients/${id}/command`, { kind }));
    toast(parts.commandSent(kind, data.client));
  } catch (e) {
    toast(e.message, true);
  }
  await poll();
  button.disabled = false;
}

$('power').addEventListener('submit', async (event) => {
  event.preventDefault();
  const now = Date.parse(data.server.time);
  const until = parts.nextTime(new FormData(event.target).get('until'), now);
  const refusal = parts.powerRefusal(until, now);
  if (refusal !== null) {
    toast(refusal, true);
    return;
  }
  if (!(await confirmed(parts.powerQuestion(data.client, until, now)))) return;
  try {
    await post(`clients/${id}/power-off`, { until });
    toast(parts.commandSent('power_off', data.client));
  } catch (e) {
    toast(e.message, true);
  }
  await poll();
});

document.addEventListener('click', (event) => {
  const button = event.target.closest('button');
  if (button === null || data === null) return;
  if (button.dataset.command !== undefined) send(button);
  else if (button.dataset.action === 'copy') copy($('command'));
  else if (button.dataset.action === 'reset') resetSettings();
});

$('level').addEventListener('change', poll);

start((etag) => fetchClient(id, $('level').value, etag), render);

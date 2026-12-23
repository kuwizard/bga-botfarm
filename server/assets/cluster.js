// The cluster page: polls one cluster, redraws what changed, and sends the triage.
import { fetchCluster, post } from './api.js';
import { plural } from './format.js';
import { markdown } from './markdown.js';
import { $, confirmed, created, draw, drawList, poll, start, toast } from './page.js';
import * as parts from './triage-views.js';

const MEMBERS = 200;
const MAX_MEMBERS = 10_000;
const id = document.querySelector('main').dataset.cluster;

let data = null;
let asked = MEMBERS;
/** The failures picked for a split, by id: the table is drawn anew when one more comes in. */
const picked = new Set();

function render(fresh) {
  data = fresh;
  const c = data.cluster;
  const at = Date.parse(data.server.time);
  const isOpen = c.merged_into === null;
  draw($('header'), parts.header(data, at));
  // What is being filled in is left alone
  if (!isStatusEdited()) drawStatus();
  if (!$('merge').elements.into?.value) draw($('merge'), parts.mergeForm(data.others));
  draw($('links'), parts.links(c));
  drawList($('notes'), parts.notes(c, at));
  draw($('replays'), parts.replays(c, at));
  draw($('codes'), parts.codeBars(data));
  drawMembers(at);
  for (const form of [$('status'), $('link'), $('merge'), $('note')]) form.hidden = !isOpen;
  $('split').hidden = !isOpen || c.count < 2;
  $('replay').hidden = !isOpen || c.count === 0;
  $('details').hidden = false;
}

/** Sends an action. @returns the server's answer, or null when it was refused */
async function send(action, body, form) {
  const buttons = form === null ? [] : [...form.querySelectorAll('button')];
  const alert = form?.querySelector('[role="alert"]') ?? null;
  if (alert !== null) alert.hidden = true;
  for (const button of buttons) button.disabled = true;
  try {
    return await post(`clusters/${id}/${action}`, body);
  } catch (e) {
    if (alert === null) {
      toast(e.message, true);
    } else {
      alert.textContent = e.message;
      alert.hidden = false;
    }
    return null;
  } finally {
    for (const button of buttons) button.disabled = false;
  }
}

// ---- Status

let shown = null;

const statusChange = () => parts.statusChange(new FormData($('status')), shown);
/** Also "fixed" picked and no commit yet, which is no change to send. */
const isStatusEdited = () => shown !== null && (statusChange() !== null || $('status').elements.status.value !== shown.status);

function drawStatus() {
  shown = data.cluster;
  draw($('status'), parts.statusForm(shown));
}

$('status').addEventListener('input', () => {
  const isFixed = $('status').elements.status.value === 'fixed';
  $('status').querySelector('#fixed-in').hidden = !isFixed;
  $('status').elements.fixed_in.required = isFixed;
  // Enabled without a commit too: the browser then says that it is missing
  $('status').querySelector('button').disabled = !isStatusEdited();
});

$('status').addEventListener('submit', async (event) => {
  event.preventDefault();
  const change = statusChange();
  if (change === null) return;
  const answer = await send('status', change, $('status'));
  if (answer === null) return;
  toast(`Cluster ${id} is ${parts.statusName(answer.status).toLowerCase()}`);
  shown = null;
  draw($('status'), ''); // what was picked is no part of the text draw() compares
  await poll();
  if (shown === null) drawStatus(); // the poll got no answer
});

// ---- Replays

/** @param failures the ids to replay, or null for all */
async function replay(failures) {
  const buttons = [$('replay'), $('replay-picked')];
  for (const button of buttons) button.disabled = true;
  toast(`Bundling ${data.cluster.project}’s current code…`);
  const answer = await send('replay', { failures }, null);
  if (answer !== null) {
    toast(created(answer));
    if (failures !== null) picked.clear();
  }
  await poll();
  drawMembers(Date.parse(data.server.time)); // the picks, if the poll got no answer
  for (const button of buttons) button.disabled = false;
}

async function markFixed(button) {
  const [newest] = data.cluster.replays;
  if (newest.commit === null) {
    $('fixed').innerHTML = String(parts.fixedDialog(newest));
    $('fixed').showModal();
    return;
  }
  button.disabled = true;
  if ((await send('status', { status: 'fixed', fixed_in: newest.commit }, null)) !== null) toast(`Cluster ${id} is fixed`);
  await poll();
  button.disabled = false;
}

$('fixed').addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = event.target;
  if ((await send('status', { status: 'fixed', fixed_in: form.elements.fixed_in.value.trim() }, form)) === null) return;
  $('fixed').close();
  toast(`Cluster ${id} is fixed`);
  await poll();
});

// ---- Links, merge

$('link').addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = event.target;
  if ((await send('link', { kind: form.elements.kind.value, ref: form.elements.ref.value.trim() }, form)) === null) return;
  form.elements.ref.value = '';
  await poll();
});

async function unlink(button) {
  button.disabled = true;
  await send('unlink', { kind: button.dataset.kind, ref: button.dataset.ref }, null);
  await poll();
  button.disabled = false;
}

$('merge').addEventListener('submit', async (event) => {
  event.preventDefault();
  const into = data.others.find((c) => c.id === Number($('merge').elements.into.value));
  if (into === undefined || !(await confirmed(parts.mergeQuestion(data.cluster, into)))) return;
  if ((await send('merge', { into: into.id }, null)) !== null) location.assign(`/clusters/${into.id}`);
});

// ---- Notes

const body = $('note').elements.body;

function preview() {
  draw($('preview'), markdown(body.value));
  $('preview').hidden = body.value.trim() === '';
}

body.addEventListener('input', preview);

$('note').addEventListener('submit', async (event) => {
  event.preventDefault();
  const sent = body.value;
  if ((await send('note', { body: sent }, $('note'))) === null) return;
  if (body.value === sent) body.value = ''; // not what was typed meanwhile
  preview();
  toast('Added the note');
  await poll();
});

async function deleteNote(noteId) {
  const note = data.cluster.notes.find((n) => n.id === noteId);
  if (note === undefined || !(await confirmed(parts.deleteNoteQuestion(note)))) return;
  if ((await send('delete-note', { note: noteId }, null)) !== null) toast('Deleted the note');
  await poll();
}

// ---- Failures

function drawMembers(at) {
  const known = new Set(data.members.map((f) => f.id));
  for (const failure of picked) if (!known.has(failure)) picked.delete(failure);
  draw($('members'), parts.members(data, at));
  for (const box of $('members').querySelectorAll('[name="failure"]')) box.checked = picked.has(Number(box.value));
  drawSplit();
}

function drawSplit() {
  $('split').disabled = picked.size === 0;
  $('replay-picked').hidden = picked.size === 0;
  $('replay-picked').textContent = `Replay ${plural(picked.size, 'failure')}`;
  $('split').textContent = picked.size === 0 ? 'Split: pick failures below' : `Split off ${plural(picked.size, 'failure')}`;
}

$('members').addEventListener('change', (event) => {
  if (event.target.name !== 'failure') return;
  if (event.target.checked) picked.add(Number(event.target.value));
  else picked.delete(Number(event.target.value));
  drawSplit();
});

async function split() {
  if (!(await confirmed(parts.splitQuestion(data.cluster, picked.size)))) return;
  const answer = await send('split', { failures: [...picked] }, null);
  if (answer !== null) location.assign(`/clusters/${answer.cluster}`);
}

document.addEventListener('click', (event) => {
  const button = event.target.closest('button[data-action]');
  if (button === null || data === null) return;
  const { action } = button.dataset;
  if (action === 'unlink') unlink(button);
  else if (action === 'delete-note') deleteNote(Number(button.dataset.note));
  else if (action === 'split') split();
  else if (action === 'replay') replay(null);
  else if (action === 'replay-picked') replay([...picked]);
  else if (action === 'mark-fixed') markFixed(button);
  else if (action === 'close-fixed') $('fixed').close();
  else if (action === 'more') {
    asked = Math.min(asked * 5, MAX_MEMBERS);
    poll();
  }
});

start((etag) => fetchCluster(id, asked, etag), render);

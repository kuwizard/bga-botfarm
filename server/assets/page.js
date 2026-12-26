// What the pages share: drawing only what changed, polling, toasts, dialogs, copying and a run's buttons.
import { post } from './api.js';
import { ago, clock, plural } from './format.js';
import * as views from './views.js';

const POLL_MS = 2000;
const TOAST_MS = 6000;

export const $ = (id) => document.getElementById(id);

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

export function draw(element, content) {
  const text = String(content);
  if (drawn.get(element) === text) return;
  element.innerHTML = text;
  drawn.set(element, text);
}

/** Draws a list whose items carry `data-key`, replacing only the items that changed. */
export function drawList(container, items) {
  const old = new Map([...container.children].map((child) => [child.dataset.key, child]));
  const next = items.map((item) => {
    const text = String(item);
    const holder = document.createElement('template');
    holder.innerHTML = text;
    const fresh = holder.content.firstElementChild;
    const known = old.get(fresh.dataset.key);
    if (known !== undefined && drawn.get(known) === text) return known;
    drawn.set(fresh, text);
    if (known?.open) fresh.open = true; // a <details> someone is reading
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
    const same = focused.dataset.action === undefined ? item?.querySelector('h3 a') : item?.querySelector(`[data-action="${focused.dataset.action}"]`);
    same?.focus({ preventScroll: true }); // whoever scrolled away from it stays where they are
  }
}

export function markBusy() {
  for (const button of document.querySelectorAll('button[data-run]')) button.disabled = busy.has(button.dataset.run);
}

/** "3 s ago" goes on counting while nothing else changes. */
export function tick() {
  for (const time of document.querySelectorAll('time[data-ago]')) time.textContent = ago(time.dateTime, now());
}

// ---- Polling

let timer = null;
let polling = null;
/** What this page asks for and how it shows it: set once by start(). */
let read = null;
let show = null;
let gone = false;

/**
 * Starts polling, and the things every page has.
 *
 * @param fetchData (etag) => {data, etag}, or null when nothing changed; `data.server.time` is the server's clock
 * @param render (data) => void
 */
export function start(fetchData, render) {
  read = fetchData;
  show = render;
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) poll();
  });
  setInterval(tick, 1000);
  poll();
}

/** One poll at a time; a call during one waits for it and then asks again, so an action's effect is seen. */
export async function poll() {
  clearTimeout(timer);
  while (polling !== null) await polling;
  polling = pollOnce();
  await polling;
  polling = null;
  clearTimeout(timer);
  if (!document.hidden && !gone) timer = setTimeout(poll, POLL_MS);
}

async function pollOnce() {
  try {
    const answer = await read(etag);
    lastAnswer = Date.now();
    if (answer !== null) {
      skew = Date.parse(answer.data.server.time) - Date.now();
      show(answer.data);
      markBusy();
      tick();
      etag = answer.etag; // after show: data that couldn't be drawn is asked for again
    }
    $('problem').hidden = true;
  } catch (e) {
    console.error(e);
    gone = e.status === 404; // what the page is about doesn't exist, and asking again won't change that
    const since = lastAnswer === null ? '' : ` Last answer ${ago(new Date(lastAnswer).toISOString(), Date.now())}; what you see is from then.`;
    $('problem').textContent = gone ? `${e.message}.` : `Can’t update from the server: ${e.message}.${since} Trying again every ${POLL_MS / 1000} s.`;
    $('problem').hidden = false;
  }
}

// ---- Actions

let toastTimer = null;

export function toast(text, isError = false) {
  clearTimeout(toastTimer);
  $('toast').textContent = text;
  $('toast').classList.toggle('error', isError);
  $('toast').hidden = false;
  toastTimer = setTimeout(() => { $('toast').hidden = true; }, isError ? 2 * TOAST_MS : TOAST_MS);
}

export const created = (r) => `Started ${r.run}: ${plural(r.games, 'game')} on ${r.code}${
  Object.entries(r.off ?? {}).map(([name, until]) => `. ${name} is off until ${clock(until, now())}, and joins then`).join('')}`;

const DONE = {
  stop: (r) => (r.status === 'stopping' ? `Stopping ${r.run}: clients are ending their games` : `Stopped ${r.run}`),
  pause: (r) => `Paused ${r.run}. Games already with clients finish`,
  resume: (r) => `Resumed ${r.run}`,
  include: (r, { client }) => `${client} plays ${r.run} from now on`,
  exclude: (r, { client }) => `Excluded ${client} from ${r.run}. It ends the games it is playing`,
  'restart-on-current': created,
};

/**
 * Asks when the action can't be taken back, does it, and polls.
 *
 * @param run as the state has it @param active the ids of its project's active runs @param body what the action needs
 * @returns the server's answer, or null when it wasn't done
 */
export async function runAction(action, run, active, body = {}) {
  const question = views.confirmation(action, run, active);
  if (question !== null && !(await confirmed(question))) return null;
  busy.add(run.id);
  markBusy();
  if (action === 'restart-on-current') toast(`Bundling ${run.project}’s current code…`);
  let answer = null;
  try {
    answer = await post(`runs/${run.id}/${action}`, body);
    toast(DONE[action](answer, body));
  } catch (e) {
    toast(e.message, true);
  }
  await poll();
  busy.delete(run.id);
  markBusy();
  return answer;
}

/** @param question {title, text, button} @returns whether the answer was yes */
export function confirmed(question) {
  const dialog = $('confirm');
  dialog.innerHTML = String(views.confirmDialog(question));
  dialog.returnValue = '';
  dialog.showModal();
  return new Promise((resolve) => {
    dialog.addEventListener('close', () => resolve(dialog.returnValue === 'yes'), { once: true });
  });
}

/** The clipboard API needs HTTPS or localhost; a phone comes over plain HTTP inside the tailnet, and gets the old way. */
export async function copy(element) {
  try {
    await navigator.clipboard.writeText(element.textContent);
  } catch {
    getSelection().selectAllChildren(element);
    if (!document.execCommand('copy')) {
      toast('The browser didn’t allow copying. The command is selected: copy it by hand.', true);
      return;
    }
  }
  toast('Copied the command');
}

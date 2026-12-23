// The failure viewer: one failure's facts, the command that replays it, and its text with a search.
import { fetchFailure } from './api.js';
import { mark, MIN_QUERY, sections } from './failure-text.js';
import { count } from './format.js';
import { $, copy, draw, start } from './page.js';
import * as parts from './triage-views.js';

const id = document.querySelector('main').dataset.failure;

let list = null;
let marks = [];
let at = -1;

start((etag) => fetchFailure(id, etag), (data) => {
  const now = Date.parse(data.server.time);
  draw($('facts'), parts.facts(data, now));
  draw($('replay'), parts.replay(data));
  if (list === null) { // the text never changes, and someone may be reading it
    list = sections(data.failure);
    $('text').innerHTML = parts.text(list).join('');
    search();
  }
  $('details').hidden = false;
});

function search() {
  const query = $('query').value;
  const found = list.map(({ key, body }) => ({ element: $('text').querySelector(`[data-section="${key}"]`), ...mark(body, query) }));
  const isFound = found.some(({ matches }) => matches > 0);
  for (const { element, html, matches } of found) {
    element.querySelector('pre').innerHTML = String(html);
    element.querySelector('[data-matches]').textContent = matches === 0 ? '' : `${count(matches)} ${matches === 1 ? 'match' : 'matches'}`;
    if (isFound) element.open = matches > 0; // nothing found: what was being read stays open
  }
  marks = [...$('text').querySelectorAll('mark')];
  at = -1;
  if (marks.length > 0) go(1);
  else showPlace(query);
}

function showPlace(query) {
  $('place').textContent = query.length < MIN_QUERY ? '' : marks.length === 0 ? 'Not found' : `${at + 1} of ${marks.length}`;
  for (const button of document.querySelectorAll('[data-step]')) button.disabled = marks.length === 0;
}

function go(step) {
  if (marks.length === 0) return;
  marks[at]?.classList.remove('here');
  at = (at + step + marks.length) % marks.length;
  marks[at].classList.add('here');
  marks[at].closest('details').open = true;
  marks[at].scrollIntoView({ block: 'center' });
  showPlace($('query').value);
}

let timer = null;
$('query').addEventListener('input', () => {
  clearTimeout(timer);
  timer = setTimeout(search, 150); // a long game's text is 300 KB
});

$('search').addEventListener('submit', (event) => event.preventDefault());
$('query').addEventListener('keydown', (event) => {
  if (event.key === 'Enter') go(event.shiftKey ? -1 : 1);
});

document.addEventListener('click', (event) => {
  const button = event.target.closest('button');
  if (button === null) return;
  if (button.dataset.action === 'copy') copy($('command'));
  else if (button.dataset.step !== undefined) go(Number(button.dataset.step));
});

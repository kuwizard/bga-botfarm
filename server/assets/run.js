// The run page: polls one run, redraws what changed, and sends its buttons' actions.
import { fetchRun } from './api.js';
import { $, draw, drawList, runAction, start, toast } from './page.js';
import * as parts from './run-views.js';
import { run } from './views.js';

const id = document.querySelector('main').dataset.run;

let data = null;

function render(fresh) {
  data = fresh;
  const at = Date.parse(data.server.time);
  draw($('run'), run(data.run, at, { isPage: true }));
  draw($('clients'), parts.clients(data));
  draw($('tallies'), parts.tallies(data));
  drawList($('failures'), parts.failures(data));
  drawList($('errors'), parts.errors(data, at));
  draw($('durations'), parts.durations(data.durations));
  draw($('settings'), parts.settings(data));
  $('details').hidden = false;
}

async function act(action) {
  const answer = await runAction(action, data.run, data.active);
  // The restarted games are another run, with its own page
  if (action === 'restart-on-current' && answer !== null) location.assign(`/runs/${answer.run}`);
}

/** The clipboard API needs HTTPS or localhost; a phone comes over plain HTTP inside the tailnet, and gets the old way. */
async function copy(element) {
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

document.addEventListener('click', (event) => {
  const button = event.target.closest('button[data-action]');
  if (button === null || data === null) return;
  if (button.dataset.action === 'copy') copy($('command'));
  else if (button.dataset.run !== undefined) act(button.dataset.action);
});

start((etag) => fetchRun(id, etag), render);

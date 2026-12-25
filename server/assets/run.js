// The run page: polls one run, redraws what changed, and sends its buttons' actions.
import { fetchRun } from './api.js';
import { $, copy, draw, drawList, runAction, start } from './page.js';
import * as parts from './run-views.js';
import { run } from './views.js';

const id = document.querySelector('main').dataset.run;

let data = null;

function render(fresh) {
  data = fresh;
  const at = Date.parse(data.server.time);
  draw($('run'), run(data.run, at, { isPage: true }));
  draw($('players'), parts.players(data));
  draw($('clients'), parts.clients(data));
  draw($('tallies'), parts.tallies(data));
  drawList($('failures'), parts.failures(data));
  drawList($('errors'), parts.errors(data, at));
  draw($('durations'), parts.durations(data.durations));
  draw($('settings'), parts.settings(data));
  $('details').hidden = false;
}

async function act(action, client) {
  const answer = await runAction(action, data.run, data.active, client === undefined ? {} : { client });
  // The restarted games are another run, with its own page
  if (action === 'restart-on-current' && answer !== null) location.assign(`/runs/${answer.run}`);
}

document.addEventListener('click', (event) => {
  const button = event.target.closest('button[data-action]');
  if (button === null || data === null) return;
  if (button.dataset.action === 'copy') copy($('command'));
  else if (button.dataset.run !== undefined) act(button.dataset.action, button.dataset.client);
});

start((etag) => fetchRun(id, etag), render);

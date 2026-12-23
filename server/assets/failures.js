// The list of clusters: polls all of them, and filters them here, so a filter answers at once.
import { fetchFailures } from './api.js';
import { $, draw, start } from './page.js';
import * as parts from './triage-views.js';

let data = null;

/** The address has the filter, so a reload keeps it and it can be bookmarked. */
function filter() {
  const query = new URLSearchParams(location.search);
  return { project: query.get('project') ?? '', status: query.get('status') ?? '' };
}

function show() {
  const picked = filter();
  draw($('filters'), parts.filters(data, picked));
  draw($('clusters'), parts.list(data, picked, Date.parse(data.server.time)));
}

$('filters').addEventListener('change', (event) => {
  const { name } = event.target;
  const query = new URLSearchParams(Object.entries({ ...filter(), [name]: event.target.value }).filter(([, value]) => value !== ''));
  history.replaceState(null, '', query.size === 0 ? location.pathname : `?${query}`);
  show();
  $('filters').querySelector(`[name="${name}"]`).focus(); // it was drawn anew
});

start(fetchFailures, (fresh) => {
  data = fresh;
  show();
});

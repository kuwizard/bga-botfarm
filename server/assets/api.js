// The UI API (PLAN.md §8, F1).

const STATE_TIMEOUT_MS = 10_000;

/** The overview's state. @returns {data, etag}, or null when it is still the one with this etag */
export const fetchState = (etag) => read('state', { tz: Intl.DateTimeFormat().resolvedOptions().timeZone, since: etag });

/** One run's page. @param id `<project>/<time>` */
export const fetchRun = (id, etag) => read(`runs/${id}`, { since: etag });

/** @throws Error with the server's own message, and its HTTP status as `status` */
async function read(path, query) {
  const reply = await fetch(`/api/ui/${path}?${new URLSearchParams(query)}`, { cache: 'no-store', signal: AbortSignal.timeout(STATE_TIMEOUT_MS) });
  if (reply.status === 304) return null;
  if (!reply.ok) throw Object.assign(new Error(await message(reply)), { status: reply.status });
  return { data: await reply.json(), etag: (reply.headers.get('ETag') ?? '').replaceAll('"', '') };
}

/** An action. No timeout: creating a run bundles the code first. @throws Error with the server's own message */
export async function post(path, body = {}) {
  let reply;
  try {
    reply = await fetch(`/api/ui/${path}`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
  } catch {
    throw new Error('No answer from the server. Check that it is running with bin/botfarm-server status.');
  }
  if (!reply.ok) throw new Error(await message(reply));
  return reply.json();
}

async function message(reply) {
  try {
    return (await reply.json()).message;
  } catch {
    return `The server answered ${reply.status}`;
  }
}

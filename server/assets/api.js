// The UI API (PLAN.md §8, F1).

const STATE_TIMEOUT_MS = 10_000;

/** Reads the state when it changed. @returns {state, etag}, or null on 304 */
export async function fetchState(etag) {
  const query = new URLSearchParams({ tz: Intl.DateTimeFormat().resolvedOptions().timeZone, since: etag });
  const reply = await fetch(`/api/ui/state?${query}`, { cache: 'no-store', signal: AbortSignal.timeout(STATE_TIMEOUT_MS) });
  if (reply.status === 304) return null;
  if (!reply.ok) throw new Error(await message(reply));
  return { state: await reply.json(), etag: (reply.headers.get('ETag') ?? '').replaceAll('"', '') };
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

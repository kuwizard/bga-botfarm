// Numbers, sizes and times as the page writes them. Pure functions: the caller passes "now".

const whole = new Intl.NumberFormat('en-US');

export const count = (n) => whole.format(n);

/** plural(1, 'game') → "1 game", plural(1200, 'game') → "1,200 games" */
export const plural = (n, word) => `${count(n)} ${word}${n === 1 ? '' : 's'}`;

export const rate = (n) => (n >= 100 ? count(Math.round(n)) : n.toFixed(1));

/** MB → "7.9" (GB) */
export const gb = (mb) => (mb / 1024).toFixed(1);

/** Seconds → its two largest units: "3 s", "12 min", "2 h 10 min", "4 d 3 h" */
export function duration(seconds) {
  const s = Math.max(0, Math.round(seconds));
  if (s < 60) return `${s} s`;
  const min = Math.floor(s / 60);
  if (min < 60) return `${min} min`;
  const h = Math.floor(min / 60);
  if (h < 24) return min % 60 === 0 ? `${h} h` : `${h} h ${min % 60} min`;
  const d = Math.floor(h / 24);
  return h % 24 === 0 ? `${d} d` : `${d} d ${h % 24} h`;
}

/** How long one game took: "0.9 s", "23.4 s", "2 min 5 s" */
export function gameTime(ms) {
  if (ms < 59_950) return `${(ms / 1000).toFixed(1)} s`;
  const s = Math.round(ms / 1000);
  return s % 60 === 0 ? `${s / 60} min` : `${Math.floor(s / 60)} min ${s % 60} s`;
}

/** MB of one process: "144 MB" */
export const mb = (n) => `${count(Math.round(n))} MB`;

/** @param iso a time from the server @param now ms, by the server's clock */
export const ago = (iso, now) => `${duration((now - Date.parse(iso)) / 1000)} ago`;

/** The local time, with the day when it isn't today: "14:32", "Sat 5 Dec, 14:32". `zone` is for the tests. */
export function clock(iso, now, zone = undefined) {
  const at = new Date(iso);
  const day = (d) => d.toLocaleDateString('en-GB', { timeZone: zone });
  const time = at.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: zone });
  if (day(at) === day(new Date(now))) return time;
  const date = at.toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short', timeZone: zone });
  return `${date.replace(',', '')}, ${time}`;
}

// An inline SVG sparkline: one value a minute, with gaps where minutes are missing.
import { html } from './html.js';

const W = 240;
const H = 36;

/**
 * @param points [{minute: ISO time, value: number|null}], oldest first
 * @param options {now: ms, minutes: the window, max: the top of the scale, floor: a dashed line's value or null, label: for screen readers}
 */
export function sparkline(points, { now, minutes, max, floor = null, label }) {
  const end = Math.floor(now / 60000);
  const x = (minute) => round(((minute - (end - minutes)) / minutes) * W);
  const y = (value) => round(H - (Math.min(Math.max(value, 0), max) / max) * H);

  const pieces = [];
  let last = null;
  for (const point of points) {
    const minute = Math.floor(Date.parse(point.minute) / 60000);
    if (point.value === null || minute < end - minutes || minute > end) continue;
    if (last === null || minute - last > 1) pieces.push([]);
    pieces.at(-1).push([x(minute), y(point.value)]);
    last = minute;
  }
  const line = (piece) => {
    // A lone minute is a dot: a line of no length with round caps
    const all = piece.length === 1 ? [piece[0], piece[0]] : piece;
    return html`<polyline points="${all.map((p) => p.join(',')).join(' ')}"/>`;
  };
  const area = (piece) => html`<polygon points="${piece[0][0]},${H} ${piece.map((p) => p.join(',')).join(' ')} ${piece.at(-1)[0]},${H}"/>`;

  return html`<svg class="sparkline" viewBox="0 0 ${W} ${H}" preserveAspectRatio="none" role="img" aria-label="${label}">${
    pieces.map(area)}${pieces.map(line)}${
    floor === null ? null : html`<line x1="0" x2="${W}" y1="${y(floor)}" y2="${y(floor)}"/>`}</svg>`;
}

const round = (n) => Math.round(n * 10) / 10;

// A failure's text cut into its sections, and the search inside it. Pure functions.
import { html } from './html.js';

/**
 * The headings the games' reports write (`RandomPlayTest::failureReport` in Nemesis). Moves and requests have lines
 * that start with ── too ("── actConfirmTurn (player 2001)"), so only these count.
 */
const HEADINGS = [
  ['moves', /^── (Moves\b.*)$/],
  ['args', /^── (The args\b.*)$/],
  ['requests', /^── (The last \d+ requests.*)$/],
];

/** @param failure `{text, detail}` @returns [{key, title, body}], the message first */
export function sections(failure) {
  const all = [{ key: 'message', title: 'Message', lines: [] }];
  for (const line of failure.text.split('\n')) {
    const [key, pattern] = HEADINGS.find(([, p]) => p.test(line)) ?? [];
    if (key === undefined) all.at(-1).lines.push(line);
    else all.push({ key, title: line.match(pattern)[1], lines: [] });
  }
  const found = all.map(({ key, title, lines }) => ({ key, title, body: lines.join('\n').replace(/^\s*\n|\s+$/g, '') }));

  // A game whose text has no such sections still sent them, structured
  const { moves_tail: moves, args, trace } = failure.detail ?? {};
  const add = (key, title, body) => {
    if (!found.some((s) => s.key === key)) found.push({ key, title, body });
  };
  const line = (value) => (typeof value === 'string' ? value : JSON.stringify(value));
  if (moves?.length > 0) add('moves', `The last ${moves.length} moves`, moves.map(line).join('\n'));
  if (args !== null && args !== undefined && Object.keys(args).length > 0) add('args', 'The args the last move was picked from', JSON.stringify(args, null, 2));
  if (trace?.length > 0) add('requests', `The last ${trace.length} requests`, trace.map(line).join('\n'));
  return found;
}

/** One letter would mark half of a long game's moves. */
export const MIN_QUERY = 2;

/** The text with every match of the query marked. @returns {html, matches} */
export function mark(text, query) {
  if (query.length < MIN_QUERY) return { html: html`${text}`, matches: 0 };
  const parts = [];
  let end = 0;
  let matches = 0;
  for (const m of text.matchAll(new RegExp(query.replace(/[\\^$.*+?()[\]{}|/-]/g, '\\$&'), 'gi'))) {
    parts.push(text.slice(end, m.index), html`<mark>${m[0]}</mark>`);
    end = m.index + m[0].length;
    matches++;
  }
  return { html: html`${parts}${text.slice(end)}`, matches };
}

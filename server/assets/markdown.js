// Notes' Markdown as HTML: headings, lists, code, quotes, links, bold and italic. Everything else is text, HTML
// included: every piece goes through html``, which escapes it.
import { html } from './html.js';

/** Code first, so nothing inside it is read as anything else. A link goes to a web page or to one of the dashboard's. */
const INLINE = /(`+)(.+?)\1(?!`)|\[([^\]]+)\]\((https?:\/\/[^\s)]+|\/(?!\/)[^\s)]*)\)|(https?:\/\/[^\s<>]*[^\s<>.,;:!?)'"\]])|\*\*(?=\S)(.+?\S|\S)\*\*|(?<![\w*])([*_])(?=\S)([^*_]*[^\s*_])\7(?![\w*])/g;

function inline(text) {
  const parts = [];
  let end = 0;
  for (const m of text.matchAll(INLINE)) {
    parts.push(text.slice(end, m.index));
    end = m.index + m[0].length;
    if (m[2] !== undefined) parts.push(html`<code>${m[2].length > 2 ? m[2].replace(/^ (.*) $/, '$1') : m[2]}</code>`);
    else if (m[3] !== undefined) parts.push(html`<a href="${m[4]}">${inline(m[3])}</a>`);
    else if (m[5] !== undefined) parts.push(html`<a href="${m[5]}">${m[5]}</a>`);
    else if (m[6] !== undefined) parts.push(html`<strong>${inline(m[6])}</strong>`);
    else parts.push(html`<em>${inline(m[8])}</em>`);
  }
  parts.push(text.slice(end));
  return parts;
}

const FENCE = /^\s*(```+|~~~+)/;
const HEADING = /^(#{1,6})\s+(.*?)\s*#*$/;
const ITEM = /^(\s*)([-*+]|\d{1,9}[.)])\s+(.*)$/;
const QUOTE = /^\s*>\s?/;
const startsBlock = (line) => FENCE.test(line) || HEADING.test(line) || ITEM.test(line) || QUOTE.test(line);

/** @param text the note as written */
export function markdown(text) {
  return blocks(text.replace(/\r\n?/g, '\n').split('\n'));
}

function blocks(lines) {
  const out = [];
  let i = 0;
  /** Takes lines while they match. */
  const take = (matches) => {
    const from = i;
    while (i < lines.length && matches(lines[i])) i++;
    return lines.slice(from, i);
  };
  while (i < lines.length) {
    const line = lines[i];
    const fence = line.match(FENCE);
    const heading = line.match(HEADING);
    if (line.trim() === '') {
      i++;
    } else if (fence !== null) {
      i++;
      const body = take((l) => !l.trim().startsWith(fence[1]));
      i++; // the closing fence; a note that forgot it is code to its end
      out.push(html`<pre>${body.join('\n')}</pre>`);
    } else if (heading !== null) {
      i++;
      out.push(headings[Math.min(heading[1].length, 4) - 1](inline(heading[2])));
    } else if (QUOTE.test(line)) {
      out.push(html`<blockquote>${blocks(take((l) => QUOTE.test(l)).map((l) => l.replace(QUOTE, '')))}</blockquote>`);
    } else if (ITEM.test(line)) {
      out.push(list(take((l) => ITEM.test(l) || /^\s+\S/.test(l))));
    } else {
      i++;
      const more = take((l) => l.trim() !== '' && !startsBlock(l));
      // A line break is kept: notes are written as they should look
      out.push(html`<p>${[line, ...more].map((l, n) => html`${n > 0 && html`<br>`}${inline(l.trim())}`)}</p>`);
    }
  }
  return html`${out}`;
}

/** The page has its own h1 and h2 above the notes. */
const headings = [
  (content) => html`<h3>${content}</h3>`, (content) => html`<h4>${content}</h4>`,
  (content) => html`<h5>${content}</h5>`, (content) => html`<h6>${content}</h6>`,
];

/** A list whose first line is an item; what is indented under an item belongs to it. */
function list(lines) {
  const [, indent, marker] = lines[0].match(ITEM);
  const items = [];
  for (const line of lines) {
    const item = line.match(ITEM);
    if (item !== null && item[1].length <= indent.length) items.push({ text: item[3], under: [] });
    else items.at(-1).under.push(line);
  }
  const content = items.map(({ text, under }) => {
    const nested = under.findIndex((l) => startsBlock(l));
    const wrapped = nested === -1 ? under : under.slice(0, nested);
    return html`<li>${inline([text, ...wrapped.map((l) => l.trim())].join(' '))}${nested !== -1 && blocks(under.slice(nested))}</li>`;
  });
  return /\d/.test(marker) ? html`<ol start="${parseInt(marker, 10)}">${content}</ol>` : html`<ul>${content}</ul>`;
}

/** The first line that says something, without its Markdown marks: for a list of clusters. */
export function firstLine(text) {
  const line = text.split(/\r?\n/).find((l) => l.trim() !== '' && !FENCE.test(l)) ?? '';
  return line.replace(HEADING, '$2').replace(ITEM, '$3').replace(QUOTE, '').replace(/\*\*|`/g, '').trim();
}

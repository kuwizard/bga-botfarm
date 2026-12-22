// HTML as template strings that escape by default: names, notes and failure titles are data.

class Raw {
  constructor(text) {
    this.text = text;
  }
  toString() {
    return this.text;
  }
}

const ENTITIES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };

function part(value) {
  if (value instanceof Raw) return value.text;
  if (Array.isArray(value)) return value.map(part).join('');
  if (value === null || value === undefined || value === false) return '';
  return String(value).replace(/[&<>"']/g, (c) => ENTITIES[c]);
}

/** html`<b>${text}</b>`: values are escaped, unless they come from html`` themselves. null and false print nothing. */
export function html(strings, ...values) {
  return new Raw(strings.reduce((all, s, i) => all + part(values[i - 1]) + s));
}

import assert from 'node:assert/strict';
import test from 'node:test';
import { drawList } from '../../../../server/assets/page.js';

/** A card whose only focusable part is its title's link: as much of the DOM as drawList touches. */
function card(text) {
  const item = { dataset: { key: 'client-1' }, text, isConnected: false, focusedWith: null };
  const link = {
    dataset: {},
    get isConnected() { return item.isConnected; },
    closest: () => item,
    focus(options) { item.focusedWith = options; },
  };
  return Object.assign(item, { link, querySelector: () => link });
}

test('a redraw gives the focus back without scrolling to it', (t) => {
  const old = card('old');
  old.isConnected = true;
  let fresh;
  const children = [old];
  old.replaceWith = (next) => {
    children[0] = next;
    old.isConnected = false;
    next.isConnected = true;
  };
  globalThis.document = {
    activeElement: old.link,
    createElement: () => ({
      set innerHTML(text) { fresh = card(text); },
      content: { get firstElementChild() { return fresh; } },
    }),
  };
  t.after(() => delete globalThis.document);

  drawList({ children, contains: () => true }, ['new']);

  assert.equal(children[0].text, 'new');
  assert.deepEqual(children[0].focusedWith, { preventScroll: true });
});

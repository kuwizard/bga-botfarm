import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { mark, sections } from '../../../../server/assets/failure-text.js';

const TEXT = new URL('../../Export/fixtures/failures/1p-first-seed100-5a33116f64.txt', import.meta.url);

test('a real Nemesis failure', () => {
  const found = sections({ text: readFileSync(TEXT, 'utf8'), detail: { moves_tail: ['x'], args: { a: 1 }, trace: ['y'] } });
  assert.deepEqual(found.map((s) => [s.key, s.title]), [
    ['message', 'Message'], ['moves', 'Moves (player, [state], action, args)'], ['args', 'The args the last move was picked from'],
    ['requests', 'The last 10 requests'],
  ]);
  assert.match(found[0].body, /^1 players first, seed 100, move 112: Validate[\s\S]*Branch: no$/);
  assert.match(found[1].body, /^ {3}1\. 2001/);
  assert.equal(JSON.parse(found[2].body).intruderId, 29);
  assert.equal(found[3].body.match(/^── act/gm).length, 10, 'a request’s own heading starts no section');
});

test('a text without sections gets what was sent structured', () => {
  const found = sections({ text: 'LogicException: x\n#0 a.php', detail: { moves_tail: ['a', 'b'], args: { n: 1 }, trace: [{ r: 1 }] } });
  assert.deepEqual(found, [
    { key: 'message', title: 'Message', body: 'LogicException: x\n#0 a.php' },
    { key: 'moves', title: 'The last 2 moves', body: 'a\nb' },
    { key: 'args', title: 'The args the last move was picked from', body: '{\n  "n": 1\n}' },
    { key: 'requests', title: 'The last 1 requests', body: '{"r":1}' },
  ]);
  for (const detail of [null, {}, { moves_tail: [], args: null, trace: [] }, { args: [] }]) assert.equal(sections({ text: 'x', detail }).length, 1);
});

test('search', () => {
  const found = (text, query) => {
    const { html, matches } = mark(text, query);
    return [String(html), matches];
  };
  assert.deepEqual(found('<Act> act(1) x', 'act'), ['&lt;<mark>Act</mark>&gt; <mark>act</mark>(1) x', 2]);
  assert.deepEqual(found('act(1) [a-b]', '(1) ['), ['act<mark>(1) [</mark>a-b]', 1]);
  assert.deepEqual(found('a-b', 'a-'), ['<mark>a-</mark>b', 1]);
  assert.deepEqual(found('<a', 'a'), ['&lt;a', 0]);
  assert.deepEqual(found('abc', 'zz'), ['abc', 0]);
});

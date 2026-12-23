import assert from 'node:assert/strict';
import test from 'node:test';
import { firstLine, markdown } from '../../../../server/assets/markdown.js';

const md = (text) => String(markdown(text));

test('blocks', () => {
  assert.equal(md('# A\n## B ##\n##### C\ntext\nmore\n\nnext'), '<h3>A</h3><h4>B</h4><h6>C</h6><p>text<br>more</p><p>next</p>');
  assert.equal(md('```php\n<b> *x*\n\n# no\n```\nafter'), '<pre>&lt;b&gt; *x*\n\n# no</pre><p>after</p>');
  assert.equal(md('~~~\nopen'), '<pre>open</pre>');
  assert.equal(md('> a\n> - b'), '<blockquote><p>a</p><ul><li>b</li></ul></blockquote>');
  assert.equal(md('\r\na\r\n'), '<p>a</p>');
  assert.equal(md(''), '');
});

test('lists', () => {
  assert.equal(md('- a\n- b\n  wrapped\n  - c\n  - d\n* e'), '<ul><li>a</li><li>b wrapped<ul><li>c</li><li>d</li></ul></li><li>e</li></ul>');
  assert.equal(md('3. a\n4. b'), '<ol start="3"><li>a</li><li>b</li></ol>');
  assert.equal(md('text\n- a\n\ntext'), '<p>text</p><ul><li>a</li></ul><p>text</p>');
  assert.equal(md('-not an item'), '<p>-not an item</p>');
});

test('inline', () => {
  assert.equal(md('a `**b** <i>` and ``c`d``'), '<p>a <code>**b** &lt;i&gt;</code> and <code>c`d</code></p>');
  assert.equal(md('**bold *in* it** and *it* _too_'), '<p><strong>bold <em>in</em> it</strong> and <em>it</em> <em>too</em></p>');
  assert.equal(md('snake_case_name 2 * 3 * 4'), '<p>snake_case_name 2 * 3 * 4</p>');
  assert.equal(md('[**c** 3](/clusters/3) and https://a.b/c?d=1&e.'),
    '<p><a href="/clusters/3"><strong>c</strong> 3</a> and <a href="https://a.b/c?d=1&amp;e">https://a.b/c?d=1&amp;e</a>.</p>');
});

test('nothing in a note becomes HTML or a script', () => {
  assert.equal(md('<script>x</script>'), '<p>&lt;script&gt;x&lt;/script&gt;</p>');
  assert.doesNotMatch(md('[x](javascript:alert(1)) [y](//evil.com) [z](data:text/html,x)'), /<a/);
  assert.doesNotMatch(md('[x](https://a"onclick="b) https://a"onclick="b'), /"onclick/);
});

test('the first line, for a list', () => {
  assert.deepEqual(['\n## **Cause**: `x`\nmore', '- item', '> quote', '```\ncode', ' '].map(firstLine), ['Cause: x', 'item', 'quote', 'code', '']);
});

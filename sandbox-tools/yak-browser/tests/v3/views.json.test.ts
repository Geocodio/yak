import { test } from 'node:test';
import assert from 'node:assert';
import { foldArrays, highlightJson, markChanged } from '../../src/v3/views/json.ts';

test('highlightJson colours keys, strings, numbers, booleans and null', () => {
  const out = highlightJson('{\n  "code": "free_tier_exhausted",\n  "n": 42,\n  "ok": true,\n  "x": null\n}');
  assert.match(out, /<span class="k">&quot;code&quot;<\/span>: <span class="s">&quot;free_tier_exhausted&quot;<\/span>/);
  assert.match(out, /<span class="n">42<\/span>/);
  assert.match(out, /<span class="b">true<\/span>/);
  assert.match(out, /<span class="b">null<\/span>/);
});

test('highlightJson escapes untrusted markup', () => {
  const out = highlightJson('{"a": "<script>alert(1)</script>"}');
  assert.ok(!out.includes('<script>'));
  assert.ok(out.includes('&lt;script&gt;'));
});

test('foldArrays folds long arrays of objects and highlightJson renders the fold', () => {
  const folded = foldArrays({ results: [{ a: 1 }, { a: 2 }] });
  assert.deepStrictEqual(folded, { results: '__FOLD__2' });
  assert.match(highlightJson(JSON.stringify(folded, null, 2)), /\[ 2 results, folded \]/);
  assert.deepStrictEqual(foldArrays({ results: [{ a: 1 }] }), { results: [{ a: 1 }] });
});

test('markChanged marks new lines, ignores a gained comma and structural lines', () => {
  const oldLines = ['{', '  "reference": "x"', '}'];
  const newLines = ['{', '  "resets_at": "t",', '  "reference": "x",', '}'];
  assert.deepStrictEqual(markChanged(newLines, oldLines), [false, true, false, false]);
});

test('highlightJson keeps a string with escaped quotes in one token', () => {
  const out = highlightJson('{"m":"say \\"hi 5\\" now"}');
  assert.match(out, /<span class="s">&quot;say \\&quot;hi 5\\&quot; now&quot;<\/span>/);
  assert.ok(!out.includes('<span class="n">5</span>'));
});

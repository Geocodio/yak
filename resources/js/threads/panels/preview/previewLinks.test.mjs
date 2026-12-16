import assert from 'node:assert/strict';
import { test } from 'node:test';
import { previewPaths } from './previewLinks.ts';

test('finds each preview link once, in order', () => {
    const html = '<p>See <a href="preview:/pricing.md">/pricing.md</a>, <a href="https://x.test">x</a> and <a href="preview:/pricing?plan=a&amp;b=1">/pricing</a> and <a href="preview:/pricing.md">again</a>.</p>';

    assert.deepEqual(previewPaths(html), ['/pricing.md', '/pricing?plan=a&b=1']);
});

test('ignores a preview link without a root path', () => {
    assert.deepEqual(previewPaths('<a href="preview:pricing">x</a><a href="preview:">y</a>'), []);
});

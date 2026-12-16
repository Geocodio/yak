import assert from 'node:assert/strict';
import { test } from 'node:test';
import { formatImageBytes, imageMeta, imageTypeOf, imageUrl } from './imageFiles.ts';

test('knows image paths by extension, whatever the case', () => {
    assert.equal(imageTypeOf('a/logo.PNG'), 'PNG');
    assert.equal(imageTypeOf('a.svg'), 'SVG');
    assert.equal(imageTypeOf('a.txt'), null);
    assert.equal(imageTypeOf('png'), null);
});

test('joins the two sides of a changed image and keeps one value when they agree', () => {
    assert.equal(imageMeta('PNG', { width: 32, height: 32, bytes: 2150 }, { width: 64, height: 64, bytes: 6963 }), 'PNG · 32×32 → 64×64 · 2.1 KB → 6.8 KB');
    assert.equal(imageMeta('PNG', { width: 512, height: 512, bytes: 18842 }, { width: 512, height: 512, bytes: 98509 }), 'PNG · 512×512 · 18.4 KB → 96.2 KB');
    assert.equal(imageMeta('SVG', null, { width: 64, height: 64, bytes: 1229 }), 'SVG · 64×64 · 1.2 KB');
});

test('formats sizes and addresses', () => {
    assert.equal(formatImageBytes(512), '512 B');
    assert.equal(formatImageBytes(300 * 1024), '300 KB');
    assert.equal(imageUrl('t1', { scope: 'repo', path: 'a b.png', repo: null }), '/threads/t1/files/image?scope=repo&path=a+b.png&side=after');
});

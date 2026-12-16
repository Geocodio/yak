import assert from 'node:assert/strict';
import { test } from 'node:test';
import { highlightedLines } from './highlightedLines.ts';

test('a span across lines is closed and opened again on each line', () => {
    assert.deepEqual(highlightedLines('a <span class="hljs-code">```\nx\n```</span> b\nc'), ['a <span class="hljs-code">```</span>', '<span class="hljs-code">x</span>', '<span class="hljs-code">```</span> b', 'c']);
});

test('nested spans keep their order', () => {
    assert.deepEqual(highlightedLines('<span class="a"><span class="b">1\n2</span></span>'), ['<span class="a"><span class="b">1</span></span>', '<span class="a"><span class="b">2</span></span>']);
});

test('plain text splits on newlines', () => {
    assert.deepEqual(highlightedLines('one\n\ntwo'), ['one', '', 'two']);
});

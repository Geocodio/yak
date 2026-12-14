import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isLimitTextLong, plainLimitText } from './publicLimitText.ts';

test('removes control and direction characters and keeps Markdown and links as they are written', () => {
    assert.equal(plainLimitText('  ENG-1‮ [x](https://example.test)\u0007 **bold**​  '), 'ENG-1 [x](https://example.test) **bold**');
});

test('a long source or a long need is cut', () => {
    assert.equal(isLimitTextLong('Tracker', 'ENG-1'), false);
    assert.equal(isLimitTextLong('Tracker', 'x'.repeat(161)), true);
    assert.equal(isLimitTextLong('y'.repeat(71), 'ENG-1'), true);
});

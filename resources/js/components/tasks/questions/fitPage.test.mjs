import assert from 'node:assert/strict';
import { test } from 'node:test';
import { fitPage } from './fitPage.ts';

test('lays a page out at desktop width in a narrow box', () => {
    assert.deepEqual(fitPage({ width: 400, height: 300 }, null), { width: 800, height: 600, scale: 0.5 });
    assert.deepEqual(fitPage({ width: 1000, height: 500 }, null), { width: 1000, height: 500, scale: 1 });
});

test('scales a taller page down until all of it fits', () => {
    assert.deepEqual(fitPage({ width: 1000, height: 500 }, 625), { width: 1000, height: 625, scale: 0.8 });
});

test('cuts a very long page off at half scale', () => {
    assert.deepEqual(fitPage({ width: 1000, height: 500 }, 9000), { width: 1000, height: 1000, scale: 0.5 });
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pageLayout, scaled } from './pageScale.ts';

test('a stage that is too narrow shrinks the page and keeps its desktop layout', () => {
    assert.deepEqual(pageLayout(640, 1280, true), { width: 1280, scale: 0.5 });
    assert.deepEqual(pageLayout(320, 1280, true), { width: 1280, scale: 0.25 });
});

test('at real size the page keeps its width and is not shrunk', () => {
    assert.deepEqual(pageLayout(640, 1280, false), { width: 1280, scale: 1 });
});

test('a stage with more room widens the page and never enlarges it', () => {
    assert.deepEqual(pageLayout(1600, 1280, true), { width: 1600, scale: 1 });
});

test('a page without a width of its own, or a stage not measured yet, stays as it is', () => {
    assert.deepEqual(pageLayout(640, null, true), { width: null, scale: 1 });
    assert.deepEqual(pageLayout(null, 1280, true), { width: null, scale: 1 });
});

test('scales the numbers of a box and leaves the rest', () => {
    assert.deepEqual(scaled({ x: 100, y: 50, width: 40, height: 20 }, 0.5), { x: 50, y: 25, width: 20, height: 10 });
    assert.deepEqual(scaled({ x: 100, maxY: null }, 0.5), { x: 50, maxY: null });
});

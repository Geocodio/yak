import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pagePosition, readFrameMessage } from './frameMessages.ts';

const rect = { x: 10, y: 20, width: 30, height: 40 };
const anchor = { id: 'abc', selector: '[data-yak-id="abc"]', tag: 'button', text: 'Add deal', path: 'body > div:nth-of-type(1) > button:nth-of-type(1)' };

test('accepts each message type', () => {
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.ready', version: 1 }), { type: 'yak.notes.ready', version: 1 });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.pick', anchor, rect }), { type: 'yak.notes.pick', anchor, rect });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.pick', anchor: { ...anchor, id: null }, rect }), { type: 'yak.notes.pick', anchor: { ...anchor, id: null }, rect });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.hover', rect }), { type: 'yak.notes.hover', rect });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.hover', rect: null }), { type: 'yak.notes.hover', rect: null });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.rects', items: [{ key: 'n1', rect }, { key: 'n2', rect: null }] }), { type: 'yak.notes.rects', items: [{ key: 'n1', rect }, { key: 'n2', rect: null }] });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.scroll', x: 0, y: 300 }), { type: 'yak.notes.scroll', x: 0, y: 300, maxY: null });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.key', key: 'n' }), { type: 'yak.notes.key', key: 'n' });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.key', key: 'Escape' }), { type: 'yak.notes.key', key: 'Escape' });
});

test('drops an unknown type, a string, a huge selector, a NaN rect and 501 items', () => {
    assert.equal(readFrameMessage('yak.notes.ready'), null);
    assert.equal(readFrameMessage(null), null);
    assert.equal(readFrameMessage({ type: 'yak.other' }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.pick', anchor: { ...anchor, selector: 'a'.repeat(1025) }, rect }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.pick', anchor: { ...anchor, text: 'a'.repeat(201) }, rect }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.pick', anchor: { ...anchor, tag: 'Bad Tag' }, rect }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.pick', anchor: { ...anchor, id: 'has space' }, rect }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.pick', anchor, rect: { ...rect, x: Number.NaN } }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.hover', rect: { ...rect, width: Infinity } }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.scroll', x: 'a', y: 1 }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.key', key: 'x' }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.rects', items: Array.from({ length: 501 }, (_, index) => ({ key: `k${index}`, rect })) }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.rects', items: [{ key: 'k', rect: { ...rect, y: Number.NaN } }] }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.rects', items: 'x' }), null);
});

test('pagePosition subtracts the scroll', () => {
    assert.deepEqual(pagePosition(rect, { x: 4, y: 15 }), { left: 6, top: 5 });
});

test('keeps a pick whose path is missing or too long, without the path', () => {
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.pick', anchor: { ...anchor, path: 'a'.repeat(1025) }, rect }), { type: 'yak.notes.pick', anchor: { ...anchor, path: null }, rect });
    const { path, ...withoutPath } = anchor;
    assert.equal(typeof path, 'string');
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.pick', anchor: withoutPath, rect }), { type: 'yak.notes.pick', anchor: { ...anchor, path: null }, rect });
});

test('reads a pointer message and drops one with a broken anchor or x outside 0 to 1', () => {
    const pointer = { type: 'yak.notes.pointer', anchor, x: 0.25, y: 0.75, mode: 'point' };

    assert.deepEqual(readFrameMessage(pointer), pointer);
    assert.deepEqual(readFrameMessage({ ...pointer, mode: 'note' }), { ...pointer, mode: 'note' });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.pointer', anchor: null, x: 0, y: 0, mode: 'point' }), { type: 'yak.notes.pointer', anchor: null, x: 0, y: 0, mode: 'point' });
    assert.equal(readFrameMessage({ ...pointer, anchor: { ...anchor, selector: 'a'.repeat(1025) } }), null);
    assert.equal(readFrameMessage({ ...pointer, anchor: { ...anchor, tag: 'Bad Tag' } }), null);
    assert.equal(readFrameMessage({ ...pointer, x: 1.5 }), null);
    assert.equal(readFrameMessage({ ...pointer, y: -0.1 }), null);
    assert.equal(readFrameMessage({ ...pointer, x: Number.NaN }), null);
    assert.equal(readFrameMessage({ ...pointer, mode: 'draw' }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.pointer', x: 0.5, y: 0.5, mode: 'point' }), null);
});

test('reads a scroll message with and without maxY', () => {
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.scroll', x: 0, y: 40, maxY: 2400 }), { type: 'yak.notes.scroll', x: 0, y: 40, maxY: 2400 });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.scroll', x: 0, y: 40 }), { type: 'yak.notes.scroll', x: 0, y: 40, maxY: null });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.scroll', x: 0, y: 40, maxY: 'tall' }), { type: 'yak.notes.scroll', x: 0, y: 40, maxY: null });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.scroll', x: 0, y: 40, maxY: -5 }), { type: 'yak.notes.scroll', x: 0, y: 40, maxY: null });
});

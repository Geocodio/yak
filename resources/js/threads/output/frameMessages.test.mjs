import assert from 'node:assert/strict';
import { test } from 'node:test';
import { acceptsFrameMessage, isSafePreviewPath, pagePosition, readFrameMessage } from './frameMessages.ts';

const rect = { x: 10, y: 20, width: 30, height: 40 };
const anchor = { id: 'abc', selector: '[data-yak-id="abc"]', tag: 'button', text: 'Add deal', path: 'body > div:nth-of-type(1) > button:nth-of-type(1)' };

test('accepts each message type', () => {
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.ready', version: 1 }), { type: 'yak.notes.ready', version: 1 });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.pick', anchor, rect }), { type: 'yak.notes.pick', anchor, rect });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.pick', anchor: { ...anchor, id: null }, rect }), { type: 'yak.notes.pick', anchor: { ...anchor, id: null }, rect });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.hover', rect }), { type: 'yak.notes.hover', rect });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.hover', rect: null }), { type: 'yak.notes.hover', rect: null });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.rects', items: [{ key: 'n1', rect }, { key: 'n2', rect: null }] }), { type: 'yak.notes.rects', items: [{ key: 'n1', rect }, { key: 'n2', rect: null }] });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.scroll', x: 0, y: 300 }), { type: 'yak.notes.scroll', x: 0, y: 300, maxY: null, pageHeight: null });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.key', key: 'n' }), { type: 'yak.notes.key', key: 'n' });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.key', key: 'Escape' }), { type: 'yak.notes.key', key: 'Escape' });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.turn', key: 'ArrowRight' }), { type: 'yak.notes.turn', key: 'ArrowRight' });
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
    assert.equal(readFrameMessage({ type: 'yak.notes.turn', key: 'Enter' }), null);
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
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.scroll', x: 0, y: 40, maxY: 2400, pageHeight: 3000 }), { type: 'yak.notes.scroll', x: 0, y: 40, maxY: 2400, pageHeight: 3000 });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.scroll', x: 0, y: 40 }), { type: 'yak.notes.scroll', x: 0, y: 40, maxY: null, pageHeight: null });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.scroll', x: 0, y: 40, maxY: 'tall' }), { type: 'yak.notes.scroll', x: 0, y: 40, maxY: null, pageHeight: null });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.scroll', x: 0, y: 40, maxY: -5 }), { type: 'yak.notes.scroll', x: 0, y: 40, maxY: null, pageHeight: null });
});

test('readFrameMessage drops unsafe locations', () => {
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.location', path: '/contacts/northwind?tab=calls' }), { type: 'yak.notes.location', path: '/contacts/northwind?tab=calls' });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.location', path: '/' }), { type: 'yak.notes.location', path: '/' });
    assert.equal(readFrameMessage({ type: 'yak.notes.location', path: '//x' }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.location', path: '/\\x' }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.location', path: '/a\tb' }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.location', path: `/${'a'.repeat(1024)}` }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.location', path: 5 }), null);
    assert.equal(readFrameMessage({ type: 'yak.notes.location' }), null);
});

test('isSafePreviewPath holds the same rule as the server', () => {
    assert.equal(isSafePreviewPath('/a'), true);
    assert.equal(isSafePreviewPath(`/${'a'.repeat(1023)}`), true);
    assert.equal(isSafePreviewPath('a'), false);
    assert.equal(isSafePreviewPath(''), false);
    assert.equal(isSafePreviewPath('/a\nb'), false);
    assert.equal(isSafePreviewPath('/a\u007fb'), false);
});

test('acceptsFrameMessage needs the frame window and, when given, the preview origin', () => {
    const frameWindow = {};
    assert.equal(acceptsFrameMessage({ source: frameWindow, origin: 'null' }, frameWindow, null), true);
    assert.equal(acceptsFrameMessage({ source: {}, origin: 'null' }, frameWindow, null), false);
    assert.equal(acceptsFrameMessage({ source: frameWindow, origin: 'https://t-1.yak.test' }, frameWindow, 'https://t-1.yak.test'), true);
    assert.equal(acceptsFrameMessage({ source: frameWindow, origin: 'https://other.test' }, frameWindow, 'https://t-1.yak.test'), false);
    assert.equal(acceptsFrameMessage({ source: frameWindow, origin: 'null' }, frameWindow, 'https://t-1.yak.test'), false);
    assert.equal(acceptsFrameMessage({ source: {}, origin: 'https://t-1.yak.test' }, frameWindow, 'https://t-1.yak.test'), false);
    assert.equal(acceptsFrameMessage({ source: null, origin: 'null' }, null, null), false);
});

test('reads whether a person types in the page, and nothing else in its place', () => {
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.typing', on: true }), { type: 'yak.notes.typing', on: true });
    assert.equal(readFrameMessage({ type: 'yak.notes.typing', on: 'yes' }), null);
});

test('reads an empty page with its first error cut short, and the retry page of the proxy', () => {
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.empty', on: true, error: 'x'.repeat(400) }), { type: 'yak.notes.empty', on: true, error: 'x'.repeat(300) });
    assert.deepEqual(readFrameMessage({ type: 'yak.notes.empty', on: false, error: 5 }), { type: 'yak.notes.empty', on: false, error: null });
    assert.equal(readFrameMessage({ type: 'yak.notes.empty', on: true, error: 'a\n\nb\u200b\u202ec\u0007' })?.error, 'a b c');
    for (const invisible of ['\u{fe0f}', '\u{e0100}', '\u{34f}', '\u{3164}']) {
        assert.equal(readFrameMessage({ type: 'yak.notes.empty', on: true, error: `a${invisible}b` })?.error, 'a b');
    }
    assert.equal(readFrameMessage({ type: 'yak.notes.empty' }), null);
    assert.deepEqual(readFrameMessage({ type: 'yak.preview.unreachable', on: true, extra: 1 }), { type: 'yak.preview.unreachable', on: true });
    assert.equal(readFrameMessage({ type: 'yak.preview.unreachable' }), null);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { keepHeldRows } from './heldRows.ts';

const row = (id, children = []) => ({ id, children });
const list = (threads, extra = {}) => ({ starred: [], needsYou: [], threads, ...extra });
const ids = (rows) => rows.map((item) => item.id);

test('a held row the new answer dropped stays where it was', () => {
    const previous = list([row('a'), row('closing'), row('c')]);
    const next = list([row('a'), row('c')]);

    assert.deepEqual(ids(keepHeldRows(previous, next, new Set(['closing'])).threads), ['a', 'closing', 'c']);
});

test('without a hold, the new answer is taken as it is', () => {
    const next = list([row('a')]);

    assert.equal(keepHeldRows(list([row('a'), row('b')]), next, new Set()), next);
    assert.equal(keepHeldRows(null, next, new Set(['b'])), next);
});

test('a held sub-thread stays under its parent', () => {
    const previous = list([row('parent', [row('one'), row('closing')])]);
    const next = list([row('parent', [row('one')])]);

    assert.deepEqual(ids(keepHeldRows(previous, next, new Set(['closing'])).threads[0].children), ['one', 'closing']);
});

test('a held row that moved to another list is not doubled', () => {
    const previous = list([row('closing')]);
    const next = list([], { starred: [row('closing')] });
    const kept = keepHeldRows(previous, next, new Set(['closing']));

    assert.deepEqual(ids(kept.threads), []);
    assert.deepEqual(ids(kept.starred), ['closing']);
});

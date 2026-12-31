import assert from 'node:assert/strict';
import { test } from 'node:test';
import { findRow, keepHeldRows, withoutHiddenRows } from './heldRows.ts';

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

test('a hidden row leaves every list, also as a sub-thread, and the rest stays', () => {
    const data = list([row('a'), row('merged'), row('parent', [row('merged'), row('one')])], { starred: [row('merged')], needsYou: [row('merged'), row('b')], attentionCount: 3 });
    const shown = withoutHiddenRows(data, new Set(['merged']));

    assert.deepEqual(ids(shown.threads), ['a', 'parent']);
    assert.deepEqual(ids(shown.threads[1].children), ['one']);
    assert.deepEqual(ids(shown.starred), []);
    assert.deepEqual(ids(shown.needsYou), ['b']);
    assert.equal(shown.attentionCount, 3);
});

test('with nothing hidden the list is taken as it is', () => {
    const data = list([row('a')]);

    assert.equal(withoutHiddenRows(data, new Set()), data);
});

test('a build is held and hidden under its idea as a sub-thread is', () => {
    const idea = (...builds) => list([{ ...row('idea'), builds }]);
    const kept = keepHeldRows(idea(row('one'), row('closing')), idea(row('one')), new Set(['closing']));

    assert.deepEqual(ids(kept.threads[0].builds), ['one', 'closing']);
    assert.deepEqual(ids(withoutHiddenRows(kept, new Set(['closing'])).threads[0].builds), ['one']);
    assert.equal(findRow(kept, 'one')?.id, 'one');
    // The last build closes, so the answer has no builds at all.
    assert.deepEqual(ids(keepHeldRows(idea(row('closing')), list([row('idea')]), new Set(['closing'])).threads[0].builds), ['closing']);
});

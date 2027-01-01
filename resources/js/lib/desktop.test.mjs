import assert from 'node:assert/strict';
import { test } from 'node:test';
import { tabStatusForThread } from './desktop.ts';

test('the states that wait for the person show the accent dot', () => {
    for (const state of ['needs_you', 'review_for_you', 'ready_to_merge', 'your_turn']) {
        assert.equal(tabStatusForThread(state), 'needsYou', state);
    }
});
test('the states that run show the working dot', () => {
    for (const state of ['working', 'checks_running']) {
        assert.equal(tabStatusForThread(state), 'working', state);
    }
});
test('the other states show no dot', () => {
    for (const state of ['waiting_on_others', 'merged', 'closed', null]) {
        assert.equal(tabStatusForThread(state), 'none', String(state));
    }
});

import { viewerStateInList } from './desktop.ts';

const row = (id, viewerState, children = []) => ({ id, viewerState, children });
const list = { starred: [row('a', 'working')], needsYou: [row('b', 'needs_you')], threads: [row('c', 'review_for_you', [row('d', 'checks_running')])], merged: [row('e', 'merged')] };

test('the list gives a thread its own row state', () => {
    assert.equal(viewerStateInList(list, 'b'), 'needs_you');
    assert.equal(viewerStateInList(list, 'c'), 'review_for_you');
    assert.equal(viewerStateInList(list, 'e'), 'merged');
});
test('a thread that needs an owner has the state of its row', () => assert.equal(viewerStateInList({ ...list, needsOwner: [row('f', 'needs_you')] }, 'f'), 'needs_you'));
test('a snoozed thread has the state of its row', () => assert.equal(viewerStateInList({ ...list, snoozed: [row('g', 'working')] }, 'g'), 'working'));
test('an error has the state of its row, unless a teammate claimed it', () => {
    const withError = (errorOwner) => ({ ...list, errorFixes: [{ ...row('h', 'needs_you'), errorOwner }] });
    assert.equal(viewerStateInList(withError(null), 'h'), 'needs_you');
    assert.equal(viewerStateInList(withError({ name: 'Jane Cooper', isYou: true }), 'h'), 'needs_you');
    assert.equal(viewerStateInList(withError({ name: 'Priya Shah', isYou: false }), 'h'), null);
});
test('a sub-thread is found under its main thread', () => assert.equal(viewerStateInList(list, 'd'), 'checks_running'));
test('a thread the list does not hold, or no list, gives null', () => {
    assert.equal(viewerStateInList(list, 'zzz'), null);
    assert.equal(viewerStateInList(null, 'a'), null);
});

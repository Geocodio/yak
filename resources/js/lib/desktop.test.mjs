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

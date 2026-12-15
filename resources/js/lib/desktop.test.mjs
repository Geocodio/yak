import assert from 'node:assert/strict';
import { test } from 'node:test';
import { tabStatusForThread } from './desktop.ts';

const status = (key, hasFailed = false) => tabStatusForThread({ status: { key }, hasFailed });

test('a running thread is working', () => assert.equal(status('working'), 'working'));
test('a thread that waits for the person needs them', () => {
    assert.equal(status('needs_you'), 'needsYou');
    assert.equal(status('waiting_for_co_owner'), 'needsYou');
});
test('a failed thread is failed', () => assert.equal(status('stopped', true), 'failed'));
test('a finished or closed thread shows no dot', () => {
    assert.equal(status('done'), 'none');
    assert.equal(status('closed'), 'none');
    assert.equal(status('stopped'), 'none');
});
test('a failed thread that waits for the person still needs them', () => assert.equal(status('needs_you', true), 'needsYou'));

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { resolveFragment } from './resolveFragment.ts';

test('an old turn link points at the first message of that follow-up task', () => {
    assert.equal(resolveFragment('turn-abc12345', { abc12345: 'message-u1' }), 'message-u1');
    assert.equal(resolveFragment('turn-unknown', {}), 'turn-unknown');
});

test('the old questions and co-owner names point at their cards', () => {
    assert.equal(resolveFragment('questions', {}), 'card-question');
    assert.equal(resolveFragment('co-owner', {}), 'card-co-owner');
});

test('any other fragment stays as it is', () => {
    assert.equal(resolveFragment('message-m5:0', {}), 'message-m5:0');
});

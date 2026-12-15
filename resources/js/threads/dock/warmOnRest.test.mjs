import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isWarmDue, warmsOnRest } from './warmOnRest.logic.ts';

test('a thread is warmed once a minute', () => {
    assert.equal(isWarmDue(undefined, 1000), true);
    assert.equal(isWarmDue(1000, 30_999), false);
    assert.equal(isWarmDue(1000, 61_000), true);
});

test('resting on Preview or Terminal warms only a thread with a repository', () => {
    assert.equal(warmsOnRest('preview', false), true);
    assert.equal(warmsOnRest('terminal', false), true);
    assert.equal(warmsOnRest('preview', true), false);
    assert.equal(warmsOnRest('terminal', true), false);
    assert.equal(warmsOnRest('files', false), false);
});

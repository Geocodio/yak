import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isWarmDue } from './warmOnRest.logic.ts';

test('a thread is warmed once a minute', () => {
    assert.equal(isWarmDue(undefined, 1000), true);
    assert.equal(isWarmDue(1000, 30_999), false);
    assert.equal(isWarmDue(1000, 61_000), true);
});

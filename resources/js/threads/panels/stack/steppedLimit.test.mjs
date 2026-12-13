import assert from 'node:assert/strict';
import { test } from 'node:test';
import { steppedLimit } from './steppedLimit.ts';

test('as many as fit stands above the largest number, so nothing is one more than it', () => {
    assert.equal(steppedLimit(0, 1, 4), 0);
    assert.equal(steppedLimit(4, 1, 4), 0);
    assert.equal(steppedLimit(0, -1, 4), 4);
});

test('numbers go up and down by one and never below one', () => {
    assert.equal(steppedLimit(2, 1, 4), 3);
    assert.equal(steppedLimit(3, -1, 4), 2);
    assert.equal(steppedLimit(1, -1, 4), 1);
});

test('a saved number above the largest one that is allowed now steps down to what is allowed', () => {
    assert.equal(steppedLimit(6, -1, 4), 4);
    assert.equal(steppedLimit(6, 1, 4), 0);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { nextThreadAfter } from './nextThread.ts';

test('the row below the closed thread opens next', () => {
    assert.equal(nextThreadAfter(['a', 'b', 'c'], 'b'), 'c');
});

test('the last row gives way to the row above it', () => {
    assert.equal(nextThreadAfter(['a', 'b', 'c'], 'c'), 'b');
});

test('a thread listed twice, as in Starred and its group, moves on from its first place', () => {
    assert.equal(nextThreadAfter(['b', 'a', 'b', 'c'], 'b'), 'a');
});

test('a thread the list does not show gives way to the first row', () => {
    assert.equal(nextThreadAfter(['a', 'b'], 'z'), 'a');
});

test('nothing opens when no other thread is listed', () => {
    assert.equal(nextThreadAfter(['a'], 'a'), null);
    assert.equal(nextThreadAfter([], 'a'), null);
});

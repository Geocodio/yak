import assert from 'node:assert/strict';
import { test } from 'node:test';
import { splitStarts } from './failedStarts.ts';

const child = (id, state, startFailedAt = null) => ({ id, state, startFailedAt });
const ids = ({ failed, starting }) => [failed.map(({ id }) => id), starting.map(({ id }) => id)];
const press = (kind, failedAt) => ({ kind, failedAt });

test('only a failed first start shows, and a first start that runs does not', () => {
    assert.deepEqual(ids(splitStarts([child('a', 'failed', 'T1'), child('b', 'starting'), child('c', 'failed')], {})), [['a'], []]);
});

test('a press shows as starting until the sub-thread works', () => {
    const presses = { a: press('start', 'T1') };

    assert.deepEqual(ids(splitStarts([child('a', 'failed', 'T1')], presses)), [[], ['a']]);
    assert.deepEqual(ids(splitStarts([child('a', 'starting')], presses)), [[], ['a']]);
    assert.deepEqual(ids(splitStarts([child('a', 'working')], presses)), [[], []]);
});

test('a start that fails again shows again', () => {
    assert.deepEqual(ids(splitStarts([child('a', 'failed', 'T2')], { a: press('start', 'T1') })), [['a'], []]);
});

test('a sub-thread that closes stays until it is closed', () => {
    const presses = { a: press('close', 'T1') };

    assert.equal(splitStarts([child('a', 'failed', 'T1')], presses).isClosing, true);
    assert.deepEqual(ids(splitStarts([child('a', 'closed')], presses)), [[], []]);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { meterTone, shortList, stateBadge } from './serverRules.ts';

test('meters warn from 75% and fail over 90%', () => {
    assert.deepEqual([74, 75, 90, 91].map(meterTone), ['bg-ok', 'bg-warn', 'bg-warn', 'bg-fail']);
});

test('the badge counts the failed copies', () => {
    assert.equal(stateBadge({ state: 'problem', problem: '2 template copies failed' }).label, 'Active, 2 problems');
    assert.equal(stateBadge({ state: 'problem', problem: 'The sandbox disk is over 90% full' }).label, 'Active, 1 problem');
});

test('a long list keeps what needs attention and the newest ready copies, in order', () => {
    const copy = (id, state, hour) => ({ id, state, at: `2026-03-02T${String(hour).padStart(2, '0')}:00:00+00:00` });
    const copies = [copy(1, 'failed', 1), ...Array.from({ length: 10 }, (_, index) => copy(index + 2, 'ready', index))];

    assert.deepEqual(shortList(copies).map(({ id }) => id), [1, 5, 6, 7, 8, 9, 10, 11]);
    assert.equal(shortList(copies.slice(0, 8)).length, 8);
});

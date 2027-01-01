import assert from 'node:assert/strict';
import { test } from 'node:test';
import { breakdownFor, firstBusyAccount, nextLimit, periodLabel, shareBars, usd } from './usageBreakdown.ts';

const groups = (deep, fast, thread, setup, ask = [0, 0]) => ({ ask: { runs: ask[0], costUsd: ask[1] }, deep: { runs: deep[0], costUsd: deep[1] }, fast: { runs: fast[0], costUsd: fast[1] }, thread: { runs: thread[0], costUsd: thread[1] }, setup: { runs: setup[0], costUsd: setup[1] } });
const periods = [
    { accountId: 1, days: 14, groups: groups([55, 217.25], [384, 183.92], [245, 156.58], [45, 18.1]) },
    { accountId: 2, days: 14, groups: groups([0, 0], [0, 0], [0, 0], [0, 0]) },
];

test('splits an account into its kinds of work with their shares', () => {
    const breakdown = breakdownFor(periods, 1, 14);

    assert.equal(breakdown.runs, 729);
    assert.equal(breakdown.total.toFixed(2), '575.85');
    assert.deepEqual(breakdown.rows.map((row) => [row.key, row.percent]), [['deep', 38], ['fast', 32], ['thread', 27], ['setup', 3]]);
    assert.equal(breakdown.rows[0].perRun.toFixed(2), '3.95');
});

test('shows an idle or unknown account as empty rows', () => {
    for (const breakdown of [breakdownFor(periods, 2, 14), breakdownFor(periods, 9, 7)]) {
        assert.equal(breakdown.total, 0);
        assert.deepEqual(breakdown.rows.map((row) => [row.percent, row.perRun]), [[0, null], [0, null], [0, null], [0, null]]);
    }
});

test('opens on the first account with usage', () => {
    assert.equal(firstBusyAccount(periods, [2, 1]), 1);
    assert.equal(firstBusyAccount(periods, [2]), 2);
    assert.equal(firstBusyAccount(periods, []), null);
});

test('scales share bars to the largest share', () => {
    assert.deepEqual(shareBars([{ name: 'Logic', costUsd: 6 }, { name: 'Tests', costUsd: 3 }, { name: 'Other', costUsd: 1.5 }]).map((bar) => [bar.width, bar.percent]), [[100, 57], [50, 29], [25, 14]]);
    assert.deepEqual(shareBars([]), []);
});

test('pages the list ten at a time up to the cap', () => {
    assert.equal(nextLimit(10, 312), 20);
    assert.equal(nextLimit(10, 10), null);
    assert.equal(nextLimit(195, 312), 200);
    assert.equal(nextLimit(200, 312), null);
});

test('formats periods and amounts', () => {
    assert.deepEqual([7, 14, 35].map(periodLabel), ['7 days', '14 days', '5 weeks']);
    assert.equal(usd(1234.5), '$1,234.50');
});

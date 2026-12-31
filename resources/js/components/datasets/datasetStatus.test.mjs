import assert from 'node:assert/strict';
import { test } from 'node:test';
import { datasetStatus, sizeText, timeBetween } from './datasetStatus.ts';

const now = Date.parse('2026-12-01T12:00:00Z');
const dataset = (values) => ({ dataAt: null, checkedAt: null, nextCheckAt: null, reason: null, failedAttempts: 0, ...values });

test('says a time in the largest unit that reads well', () => {
    assert.deepEqual([0, 1, 59, 60, 47 * 60, 72 * 60].map((minutes) => timeBetween(now, now + minutes * 60_000)), ['1 minute', '1 minute', '59 minutes', '1 hour', '47 hours', '3 days']);
});

test('names the size, or that there is no limit', () => {
    assert.deepEqual([sizeText(1200), sizeText(null)], ['Up to 1,200 GB', 'No limit']);
});

test('a failed download says why, when Yak tries again and what sandboxes hold', () => {
    const status = datasetStatus(dataset({ state: 'failed', reason: 'Exit code 22.', failedAttempts: 2, dataAt: '2026-11-28T12:00:00Z', nextCheckAt: '2026-12-01T14:00:00Z' }), now);

    assert.equal(status.title, 'The last 2 downloads failed');
    assert.equal(status.text, 'Exit code 22. Yak tries again in 2 hours. Sandboxes keep the data from 3 days ago.');
});

test('a check whose time has passed comes within a minute', () => {
    assert.match(datasetStatus(dataset({ state: 'ready', nextCheckAt: '2026-12-01T11:00:00Z' }), now).text, /within a minute/);
});

test('only a dataset that is on, approved and idle can update now', () => {
    const states = ['none', 'removed', 'blocked', 'approval', 'changed', 'off', 'updating', 'missing_login', 'paused', 'failed', 'queued', 'ready'];

    assert.deepEqual(states.filter((state) => datasetStatus(dataset({ state }), now).canUpdate), ['paused', 'failed', 'ready']);
});

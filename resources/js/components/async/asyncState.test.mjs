import assert from 'node:assert/strict';
import { test } from 'node:test';
import { fetchedView, isStillWorking, isWaitingOn } from './asyncState.ts';

const at = (iso) => new Date(iso).getTime();
const fetched = (state, extra = {}) => ({ state, data: { a: 1 }, updatedAt: '2026-01-01T00:00:00Z', error: null, ...extra });

test('maps each fetched state to a view', () => {
    const now = at('2026-01-01T00:02:00Z');

    assert.equal(fetchedView(fetched('loading', { data: null }), now), 'skeleton');
    assert.equal(fetchedView(fetched('ready'), now), 'content');
    assert.equal(fetchedView(fetched('refreshing'), now), 'refreshing');
    assert.equal(fetchedView(fetched('unreachable'), now), 'stale-unreachable');
    assert.equal(fetchedView(fetched('unreachable', { data: null, updatedAt: null }), now), 'empty-unreachable');
});

test('shows no refreshing hint while the copy is under 30 seconds old', () => {
    assert.equal(fetchedView(fetched('refreshing'), at('2026-01-01T00:00:29Z')), 'content');
    assert.equal(fetchedView(fetched('refreshing'), at('2026-01-01T00:00:30Z')), 'refreshing');
});

test('waits while anything is not ready or an action is pending', () => {
    assert.equal(isWaitingOn([fetched('ready')]), false);
    assert.equal(isWaitingOn([fetched('ready'), fetched('refreshing')]), true);
    assert.equal(isWaitingOn([fetched('ready')], [{ status: 'pending' }]), true);
    assert.equal(isWaitingOn([fetched('ready')], [{ status: 'done' }, null]), false);
});

test('says still working after 20 seconds of pending only', () => {
    const run = { status: 'pending', startedAt: '2026-01-01T00:00:00Z' };

    assert.equal(isStillWorking(run, at('2026-01-01T00:00:19Z')), false);
    assert.equal(isStillWorking(run, at('2026-01-01T00:00:20Z')), true);
    assert.equal(isStillWorking({ ...run, status: 'done' }, at('2026-01-01T00:05:00Z')), false);
});

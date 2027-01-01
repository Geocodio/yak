import assert from 'node:assert/strict';
import { test } from 'node:test';
import { causeOf, commitsBehind, syncState } from './ciCard.ts';

const behind = { checks: [{ startedAt: '2026-03-11T09:00:00Z' }, { startedAt: null }], behindBy: 12, isSynced: false, canRerun: true, sharedWithDefaultBranch: false, fix: null, conflictFix: null };
const failed = (reason) => ({ status: 'failed', result: { reason }, finishedAt: '2026-03-11T09:05:00Z' });

test('the sync row shows only where a sync can help', () => {
    assert.equal(syncState(behind, null), 'behind');

    for (const change of [{ behindBy: 0 }, { behindBy: null }, { canRerun: false }, { sharedWithDefaultBranch: true }, { fix: {} }]) {
        assert.equal(syncState({ ...behind, ...change }, null), null);
    }
});

test('the sync row follows the run', () => {
    assert.equal(syncState(behind, { status: 'pending', result: null }), 'syncing');
    assert.equal(syncState({ ...behind, behindBy: 0, isSynced: true }, { status: 'done', result: null }), 'synced');
    assert.equal(syncState(behind, failed('ci_sync_conflict')), 'conflict');
    assert.equal(syncState(behind, failed('ci_sync_refused')), 'failed');
    assert.equal(syncState({ ...behind, conflictFix: { rowId: 1, isUnderWay: true } }, failed('ci_sync_conflict')), 'resolving');
    // An old failure says nothing once the branch has every commit.
    assert.equal(syncState({ ...behind, behindBy: 0 }, failed('ci_sync_conflict')), null);
});

test('a failed sync is forgotten once CI ran after it', () => {
    const newer = { ...behind, checks: [...behind.checks, { startedAt: '2026-03-11T10:00:00Z' }] };

    assert.equal(syncState(newer, failed('ci_sync_conflict')), 'behind');
    assert.equal(syncState(newer, failed('ci_sync_refused')), 'behind');
    // A run that went silent has no end, so it still shows.
    assert.equal(syncState(newer, { ...failed('ci_sync_refused'), finishedAt: null }), 'failed');
});

test('the card blames the change only when the branch has every commit of its base', () => {
    const cause = (behindBy, alsoFails = [false], baseBranch = 'main') => causeOf({ checks: alsoFails.map((alsoFailsOnDefaultBranch) => ({ status: 'failed', alsoFailsOnDefaultBranch })), defaultBranch: 'main', baseBranch, behindBy });

    assert.match(cause(0), /So this change caused it\.$/);
    assert.match(cause(0, [false, false]), /^They pass .* caused them\.$/);
    assert.equal(cause(3), 'It passes on main, which has newer commits than this branch.');
    assert.equal(cause(3, [false], 'release'), 'It passes on main. This branch misses newer commits of release.');
    assert.equal(cause(null), 'It passes on main.');
    assert.equal(cause(0, [null]), 'Yak could not compare it with main.');
    assert.equal(cause(0, [false, true]), 'Some of these also fail on main. The others fail only here.');
});

test('one commit is singular', () => {
    assert.equal(commitsBehind(1, 'main'), '1 commit behind main');
    assert.equal(commitsBehind(12, 'master'), '12 commits behind master');
});

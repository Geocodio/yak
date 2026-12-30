import assert from 'node:assert/strict';
import { test } from 'node:test';
import { commonMethods, defaultCommonMethod, blockerCount, blockerProgress, dialogFor, defaultMethod, earlierOpen, holdReason, isStillStopped, mergeAllPlan, mergeChoices, newlyMerged, othersOpen, parseIntent, stayReason, stoppedDialog, stoppedReason, withLook } from './mergeFlow.ts';

const merge = (overrides = {}) => ({ isMergeable: true, position: 1, methods: [{ method: 'squash', label: 'Squash and merge', isAllowed: true }, { method: 'merge', label: 'Create a merge commit', isAllowed: true }, { method: 'rebase', label: 'Rebase and merge', isAllowed: false }], defaultMethod: 'squash', deletesBranchOnMerge: true, ...overrides });
const row = (number, overrides = {}) => ({ rowId: number, number, state: 'open', isDraft: false, hasConflicts: false, mergeableState: 'clean', ci: { status: 'passing' }, requiredChecks: { passed: 2, total: 2 }, approval: { approvedBy: [] }, merge: merge(), mergeAll: { isIncluded: true, waitsFor: null, mergesAfter: [] }, reviewStatus: { key: 'ready', blockers: [] }, ...overrides });
const stays = (overrides = {}, waitsFor = null) => ({ mergeAll: { isIncluded: false, waitsFor, mergesAfter: [] }, ...overrides });

test('each merge outcome opens its own dialog, and a merge that went through opens none', () => {
    assert.equal(dialogFor({ outcome: 'merged', canBypass: false }), null);
    assert.equal(dialogFor({ outcome: 'head_moved', canBypass: false }), 'head_moved');
    assert.equal(dialogFor({ outcome: 'blocked', canBypass: false }), 'blocked');
    assert.equal(dialogFor({ outcome: 'blocked', canBypass: true }), 'bypass');
    assert.equal(dialogFor({ outcome: 'refused', canBypass: false }), 'refused');
    assert.equal(dialogFor({ outcome: 'needs_token', canBypass: false }), 'no_token');
});

test('a merge all that stopped opens the dialog of the pull request it stopped at', () => {
    const result = { outcome: 'blocked', canBypass: false };
    assert.deepEqual(stoppedDialog({ outcome: 'stopped', merged: [], stoppedAt: { rowId: 7, number: 419, repo: 'a/b', result } }), { rowId: 7, result, dialog: 'blocked' });
    assert.equal(stoppedDialog({ outcome: 'merged', merged: [], stoppedAt: null }), null);
});

test('the method starts as the usual one, or the first the repository allows', () => {
    assert.equal(defaultMethod(row(1)), 'squash');
    assert.equal(defaultMethod(row(1, { merge: merge({ defaultMethod: 'rebase' }) })), 'squash');
    assert.equal(defaultMethod(row(1, { merge: merge({ defaultMethod: 'merge', methods: [{ method: 'squash', isAllowed: false }, { method: 'merge', isAllowed: true }] }) })), 'merge');
    assert.equal(defaultMethod(row(1, { merge: merge({ methods: null }) })), null);
});

test('the meter counts the blockers that cleared since the dialog opened', () => {
    const blockers = [{ kind: 'failing_check' }, { kind: 'behind' }, { kind: 'missing_approval' }, { kind: 'conflicts' }];
    const open = row(1, { merge: merge({ isMergeable: false }), requiredChecks: { passed: 1, total: 2 }, mergeableState: 'behind', hasConflicts: true });
    assert.deepEqual(blockerProgress(blockers, open, [open]).cleared, [false, false, false, false]);

    const later = { ...open, requiredChecks: { passed: 2, total: 2 }, hasConflicts: false, approval: { approvedBy: ['ana'] } };
    const progress = blockerProgress(blockers, later, [open]);
    assert.deepEqual(progress.cleared, [true, false, true, true]);
    assert.equal(progress.clearedCount, 3);
    assert.equal(progress.isAllCleared, false);
});

test('a fact that looked fine when the dialog opened does not clear a blocker, a mergeable pull request does', () => {
    const stale = row(1, { merge: merge({ isMergeable: false }), mergeableState: 'blocked' });
    assert.equal(blockerProgress([{ kind: 'behind' }], stale, [stale]).isAllCleared, false);
    assert.equal(blockerProgress([{ kind: 'behind' }, { kind: 'other' }], row(1), [stale]).isAllCleared, true);
});

test('a blocker GitHub named is not cleared by a pull request that already read as mergeable', () => {
    const mergeableAtOpen = row(1, { mergeableState: 'behind' });
    assert.equal(blockerProgress([{ kind: 'other' }], mergeableAtOpen, [mergeableAtOpen]).isAllCleared, false);
    const notMergeableAtOpen = row(1, { merge: merge({ isMergeable: false }) });
    assert.equal(blockerProgress([{ kind: 'other' }], row(1), [notMergeableAtOpen]).isAllCleared, true);
});

test('a merge of several stays stopped until its pull request merged, closed or can merge again', () => {
    const conflicts = { outcome: 'blocked', headSha: 'a', blockers: [{ kind: 'conflicts' }] };
    const stopped = row(1, { headSha: 'a', hasConflicts: true, mergeableState: 'dirty', merge: merge({ isMergeable: false }) });
    assert.equal(isStillStopped(conflicts, stopped, [stopped]), true);
    assert.equal(isStillStopped(conflicts, { ...stopped, headSha: 'b', hasConflicts: false, mergeableState: 'unknown' }, [stopped]), true);
    assert.equal(isStillStopped(conflicts, { ...stopped, hasConflicts: false, mergeableState: 'blocked' }, [stopped]), false);
    assert.equal(isStillStopped(conflicts, { ...stopped, state: 'merged' }, [stopped]), false);
    assert.equal(isStillStopped(conflicts, { ...stopped, state: 'closed' }, [stopped]), false);
    assert.equal(isStillStopped(conflicts, undefined, [stopped]), false);

    const refused = { outcome: 'refused', headSha: null, blockers: [] };
    assert.equal(isStillStopped(refused, stopped, [stopped]), true);
    assert.equal(isStillStopped(refused, { ...stopped, headSha: 'b' }, [stopped]), false);

    const moved = { outcome: 'head_moved', headSha: 'b', blockers: [] };
    assert.equal(isStillStopped(moved, stopped, [stopped]), true);
    assert.equal(isStillStopped(moved, { ...stopped, headSha: 'b' }, []), false);
});

test('a blocker that shows up after the merge stopped still clears', () => {
    const failing = { outcome: 'blocked', headSha: 'a', blockers: [{ kind: 'failing_check' }] };
    const lagging = row(1);
    const red = row(1, { ci: { status: 'failing' }, requiredChecks: { passed: 1, total: 2 }, merge: merge({ isMergeable: false }) });
    assert.equal(isStillStopped(failing, lagging, withLook([], lagging)), true);

    const seen = withLook([lagging], red);
    assert.equal(isStillStopped(failing, red, seen), true);
    assert.equal(withLook(seen, { ...red }), seen);
    assert.equal(isStillStopped(failing, row(1), seen), false);
});

test('merge all without a common method says each repo uses its own', () => {
    const plan = mergeAllPlan([row(418), row(419)], null);
    assert.equal(plan.button, 'Merge #418 and #419');
    assert.match(plan.caption, /^In order, each repo's default method\./);
});

test('merge all names the pull requests that merge and why the others stay', () => {
    const plan = mergeAllPlan([row(418), row(419), row(420, stays({ isDraft: true }))], 'Squash and merge');
    assert.equal(plan.button, 'Merge #418 and #419');
    assert.equal(plan.caption, 'In order, squash. #420 stays: it is a draft.');
    assert.equal(mergeAllPlan([row(418), row(419), row(420)], 'Squash and merge').button, 'Merge all 3');
    assert.equal(mergeAllPlan([row(418, stays({ mergeableState: 'behind' })), row(419)], 'Squash and merge'), null);
});

test('one that is not ready holds back only what the plan merges after it', () => {
    const plan = mergeAllPlan([row(1), row(2, stays({ hasConflicts: true })), row(3, stays({}, '#2')), row(4), row(5, stays({}, 'Docs'))], 'Create a merge commit');
    assert.deepEqual(plan.toMerge.map(({ number }) => number), [1, 4]);
    assert.match(plan.caption, /#2 stays: it has conflicts\. #3 waits for #2\. #5 waits for Docs\./);
    assert.equal(stayReason(row(5, { mergeableState: 'behind' })), 'it is behind its base');
    assert.equal(stayReason(row(5, { reviewStatus: { key: 'reviewed', blockers: [{ kind: 'teammate' }] } })), 'it needs a review');
    assert.equal(stayReason(row(5, { reviewStatus: { key: 'reviewed', blockers: [{ kind: 'checks_running' }] } })), 'its checks are running');
    assert.equal(stayReason(row(5, { reviewStatus: { key: 'reviewing', blockers: [] } })), "Yak's review is not done");
});

test('a merge of several that stopped says why in one sentence', () => {
    assert.equal(stoppedReason({ outcome: 'head_moved', blockers: [], reason: null }), 'It has new commits.');
    assert.equal(stoppedReason({ outcome: 'blocked', blockers: [{ label: 'Branch is behind' }], reason: null }), 'Branch is behind.');
    assert.equal(stoppedReason({ outcome: 'refused', blockers: [], reason: 'Not allowed.' }), 'Not allowed.');
});

test('out of order means an open pull request that this one builds on', () => {
    const after = (...mergesAfter) => ({ mergeAll: { isIncluded: true, waitsFor: null, mergesAfter } });
    const rows = [row(1), row(2), row(3, after(1, 4)), row(4, { state: 'merged', mergeAll: null })];
    assert.deepEqual(earlierOpen(rows, 3).map(({ rowId }) => rowId), [1]);
    assert.deepEqual(earlierOpen(rows, 2), []);
});

test('the button warns about the blockers it can see', () => {
    assert.equal(blockerCount(row(1, { ci: { status: 'failing' }, requiredChecks: { passed: 1, total: 2 }, hasConflicts: true })), 2);
    assert.equal(blockerCount(row(1)), 0);
});

test('a stored merge intent is read back, and rubbish is ignored', () => {
    assert.deepEqual(parseIntent('{"rowId":3,"headSha":"abc","method":"merge"}'), { rowId: 3, headSha: 'abc', method: 'merge', keepsOpen: null, action: 'merge' });
    assert.equal(parseIntent('{"rowId":3,"headSha":"abc","keepsOpen":true}').keepsOpen, true);
    assert.equal(parseIntent('{"rowId":3,"headSha":"abc","action":"draft"}').action, 'draft');
    assert.equal(parseIntent('{"rowId":3,"headSha":"abc","action":"nuke"}').action, 'merge');
    assert.equal(parseIntent('nope'), null);
    assert.equal(parseIntent(null), null);
});

test('merging several pull requests offers only the methods every repository allows', () => {
    const rows = [row(1), row(2, { merge: merge({ methods: [{ method: 'squash', label: 'Squash and merge', isAllowed: false }, { method: 'merge', label: 'Create a merge commit', isAllowed: true }, { method: 'rebase', label: 'Rebase and merge', isAllowed: true }] }) })];
    assert.deepEqual(commonMethods(rows).map(({ method, isAllowed }) => [method, isAllowed]), [['squash', false], ['merge', true], ['rebase', false]]);
    assert.equal(defaultCommonMethod(rows), 'merge');
});

test('an other blocker on a row stored as mergeable clears when the head or the merge state changes since the dialog opened', () => {
    const atOpen = row(1, { headSha: 'a', mergeableState: 'unknown' });
    assert.equal(blockerProgress([{ kind: 'other' }], atOpen, [atOpen]).isAllCleared, false);
    assert.equal(blockerProgress([{ kind: 'other' }], { ...atOpen, mergeableState: 'clean' }, [atOpen]).isAllCleared, true);
    assert.equal(blockerProgress([{ kind: 'other' }], { ...atOpen, headSha: 'b' }, [atOpen]).isAllCleared, true);
});

test('newlyMerged names the pull requests that turned merged while the page was open', () => {
    const open = { url: 'https://github.com/o/r/pull/1', state: 'open' };
    const other = { url: 'https://github.com/o/r/pull/2', state: 'open' };

    assert.deepEqual(newlyMerged([open, other], [{ ...open, state: 'merged' }, other]), [open.url]);
    assert.deepEqual(newlyMerged([{ ...open, state: 'merged' }], [{ ...open, state: 'merged' }]), []);
    assert.deepEqual(newlyMerged([], [{ ...open, state: 'merged' }]), []);
});

test('Claude picks the first choice: go on while more is to do, else the usual merge that closes it', () => {
    const labels = { usual: 'Squash and merge', keep: 'Merge and keep open', continue: 'Merge and continue', close: 'Merge and close thread' };

    assert.deepEqual(mergeChoices(null, labels), [{ label: 'Squash and merge', keepsOpen: false }, { label: 'Merge and keep open', keepsOpen: true }]);
    assert.deepEqual(mergeChoices('the docs', labels), [{ label: 'Merge and continue', keepsOpen: true }, { label: 'Merge and close thread', keepsOpen: false }]);
});

test('other work holds the thread open: another open pull request first, then what the server names', () => {
    const data = (staysOpenBecause, ...pullRequests) => ({ pullRequests, afterMerge: { remainingWork: null, staysOpenBecause, otherOpenPullRequests: 0 } });

    assert.equal(holdReason(data(null, row(1)), [1]), null);
    assert.equal(holdReason(data(null, row(1, { state: 'merged' }), row(2)), [2]), null);
    assert.equal(holdReason(data('A question is waiting for an answer.', row(1), row(2)), [1]), 'a pull request is still open');
    assert.equal(holdReason(data(null, row(1), row(2), row(3)), [1]), '2 pull requests are still open');
    assert.equal(holdReason(data('A question is waiting for an answer.', row(1)), [1]), 'a question is waiting for an answer');

    const withSiblings = (count, ...rows) => ({ pullRequests: rows, afterMerge: { remainingWork: null, staysOpenBecause: 'A pull request is still open.', otherOpenPullRequests: count } });
    assert.equal(othersOpen(withSiblings(1, row(1)), [1]), 'a pull request is still open');
    assert.equal(othersOpen(withSiblings(1, row(1), row(2)), [1]), '2 pull requests are still open');
});

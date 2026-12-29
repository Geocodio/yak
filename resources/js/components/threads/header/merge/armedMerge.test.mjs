import assert from 'node:assert/strict';
import { test } from 'node:test';
import { armedActions, armedBody, armedTitle, armLabel, mergeAnywayHead, prefersArming } from './armedMerge.ts';

const row = (overrides = {}) => ({ isDraft: false, ci: { status: 'running', passedChecks: 2, totalChecks: 4 }, requiredChecks: { passed: 2, total: 4 }, optionalFailures: [], yakReview: { status: 'none' }, mergeableState: 'blocked', hasConflicts: false, approval: { approvedBy: [], changesRequestedBy: [], requestedReviewers: [], isReviewedByYou: false, canMarkReviewed: false }, merge: { isMergeable: false }, ...overrides });

const armed = (overrides = {}) => ({ id: 1, rowId: 3, repo: 'acme/api', number: 598, url: null, state: 'armed', reason: null, detail: null, method: 'squash', methodLabel: 'Squash and merge', headSha: 'a1f93c2aa', waitsForPush: false, tellsOnly: false, source: 'menu', armedBy: { id: 9, name: 'Mathias' }, armedAt: '2026-12-17T10:00:00Z', resolvedAt: null, resolvedBy: null, ...overrides });

test('the arming label keeps the method and the word merge', () => {
    assert.equal(armLabel('Squash and merge'), 'Squash and merge when ready');
    assert.equal(armLabel('Merge'), 'Merge when ready');
});

test('while Yak works the arming button only tells the person', () => {
    assert.equal(armLabel('Squash and merge', true), 'Tell me when ready');
    assert.equal(armedTitle(armed({ tellsOnly: true })).title, 'Tell me when ready: #598');
    assert.doesNotMatch(armedBody(armed({ tellsOnly: true })), /Merges as/);
});

test('Yak working keeps arming the main button, also when the pull request could merge now', () => {
    const working = { reviewStatus: { tone: 'work' } };
    assert.equal(prefersArming(row({ merge: { isMergeable: true }, ...working })), true);
    assert.equal(prefersArming(row({ ci: { status: 'passing', passedChecks: 4, totalChecks: 4 }, requiredChecks: { passed: 4, total: 4 }, ...working })), true);
    assert.equal(prefersArming(row({ hasConflicts: true, ...working })), false);
});

test('arming is the main button only while checks run and nothing else blocks', () => {
    assert.equal(prefersArming(row()), true);
    assert.equal(prefersArming(row({ merge: { isMergeable: true } })), false);
    assert.equal(prefersArming(row({ hasConflicts: true })), false);
    assert.equal(prefersArming(row({ mergeableState: 'behind' })), false);
    assert.equal(prefersArming(row({ isDraft: true })), false);
    assert.equal(prefersArming(row({ approval: { ...row().approval, changesRequestedBy: ['sam'] } })), false);
    assert.equal(prefersArming(row({ ci: { status: 'failing', passedChecks: 2, totalChecks: 4 } })), false);
});

test('an armed merge says who armed it and which commit merges', () => {
    assert.deepEqual(armedTitle(armed()), { tone: 'info', title: 'Squash and merge when ready: #598' });
    assert.equal(armedBody(armed()), 'Armed by Mathias · commit a1f93c2. Merges as Mathias once the checks pass.');
    assert.equal(armedBody(armed({ waitsForPush: true, headSha: null })), 'Waits for the next push, then for its checks. Merges as Mathias.');
    assert.deepEqual(armedActions(armed()).map(({ key }) => key), ['cancel']);
});

test('a new comment, review or commit pauses with cancel, address and merge anyway', () => {
    const comment = armed({ state: 'paused', reason: 'comment', detail: { author: 'sam', excerpt: 'Keep this?' } });
    assert.equal(armedTitle(comment).title, 'Merge of #598 paused');
    assert.equal(armedBody(comment), 'sam commented after Mathias asked to merge, so Yak has not merged.');
    assert.deepEqual(armedActions(comment).map(({ key }) => key), ['cancel', 'address', 'merge_anyway']);

    const commit = armed({ state: 'paused', reason: 'commit', detail: { fromSha: 'a1f93c2aa', toSha: '7c0be41bb' } });
    assert.equal(armedBody(commit), 'New commits came in after Mathias asked to merge (a1f93c2 → 7c0be41), so Yak has not merged.');
    assert.equal(mergeAnywayHead(commit), '7c0be41bb');
    assert.equal(mergeAnywayHead(comment), 'a1f93c2aa');
});

test('a failing check or requested changes hold the merge and ask to address it first', () => {
    const failing = armed({ state: 'held', reason: 'check_failed', detail: { checks: ['tests (8.5)'] } });
    assert.deepEqual(armedTitle(failing), { tone: 'fail', title: 'Holding the merge of #598: a check failed' });
    assert.equal(armedBody(failing), 'tests (8.5) failed on a1f93c2. Address it before Yak merges?');
    assert.deepEqual(armedActions(failing).map(({ label }) => label), ['Cancel merge', 'Fix, then merge']);
    assert.deepEqual(armedActions(armed({ state: 'held', reason: 'changes_requested' })).map(({ label }) => label), ['Cancel merge', 'Address, then merge']);
});

test('a missing approval or another GitHub block only offers cancel', () => {
    const approval = armed({ state: 'held', reason: 'approval_needed', detail: { approvals: [], required: 1 } });
    assert.equal(armedTitle(approval).title, 'Holding the merge of #598: approval needed');
    assert.deepEqual(armedActions(approval).map(({ key }) => key), ['cancel']);
    const blocked = armed({ state: 'held', reason: 'blocked', detail: { blockers: ['Blocked by the repository rules'] } });
    assert.equal(armedBody(blocked), 'GitHub will not merge it yet: Blocked by the repository rules. Cancel, or merge from the menu once it clears.');
    assert.deepEqual(armedActions(blocked).map(({ key }) => key), ['cancel']);
});

test('final states have no buttons and say what happened', () => {
    const merged = armed({ state: 'merged', reason: 'merged', detail: { sha: 'a1f93c2aa', branchDeleted: true } });
    assert.equal(armedTitle(merged).title, 'Merged #598 as Mathias');
    assert.equal(armedBody(merged), 'Checks passed on a1f93c2 · squash and merge · branch deleted');
    assert.equal(armedBody(armed({ state: 'cancelled', reason: 'by_person', resolvedBy: 'Sam' })), 'Cancelled by Sam.');
    assert.equal(armedBody(armed({ state: 'cancelled', reason: 'expired' })), 'Nothing passed within a day, so Yak stopped waiting.');
    assert.deepEqual(armedActions(merged), []);
});

test('an armed merge says what happens to the thread when the person chose it', () => {
    assert.match(armedBody(armed({ keepsOpen: true })), /The thread stays open\.$/);
    assert.match(armedBody(armed({ keepsOpen: false })), /The thread closes after it\.$/);
    assert.match(armedBody(armed({ keepsOpen: null })), /once the checks pass\.$/);
});

test('a pull request outside the thread is named with its repository, and Yak offers no fix for it', () => {
    const outside = (overrides) => armed({ isOutside: true, ...overrides });
    assert.equal(armedTitle(outside()).title, 'Squash and merge when ready: acme/api#598');
    assert.equal(armedBody(outside({ headSha: null })), 'Armed by Mathias. Merges as Mathias once the checks pass.');

    const failing = outside({ state: 'held', reason: 'check_failed', detail: { checks: ['tests'] } });
    assert.equal(armedBody(failing), 'tests failed on a1f93c2.');
    assert.deepEqual(armedActions(failing).map(({ key }) => key), ['cancel']);
    assert.deepEqual(armedActions(outside({ state: 'paused', reason: 'comment' })).map(({ key }) => key), ['cancel', 'merge_anyway']);
});

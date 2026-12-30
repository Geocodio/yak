import assert from 'node:assert/strict';
import { test } from 'node:test';
import { reviewPageLabel, rowSummary, statusLines } from './statusRows.ts';

const row = (overrides = {}) => ({ isDraft: false, ci: { status: 'passing', passedChecks: 11, totalChecks: 11 }, requiredChecks: { passed: 11, total: 11 }, optionalFailures: [], yakReview: { status: 'none' }, mergeableState: 'clean', hasConflicts: false, approval: { approvedBy: [], changesRequestedBy: [], requestedReviewers: [], isReviewedByYou: false, canMarkReviewed: false, isOwn: false, isAskedOfYou: false, selfReview: 'none' }, state: 'open', ...overrides });

test('a clean pull request reads as CI passed, approved and no conflicts', () => {
    const lines = statusLines(row({ approval: { ...row().approval, isReviewedByYou: true } }));
    assert.deepEqual(lines.map(({ label, note }) => [label, note]), [['CI passed', '11 of 11 required'], ['You approved it', undefined], ['No conflicts', undefined]]);
});

test('an optional failure is a muted row with the Optional chip', () => {
    const lines = statusLines(row({ optionalFailures: ['Security audit'] }));
    assert.deepEqual(lines[1], { key: 'optional-Security audit', tone: 'muted', label: 'Security audit failed', chip: 'Optional' });
});

test('failing required checks, a behind branch and conflicts show as failures', () => {
    const lines = statusLines(row({ requiredChecks: { passed: 9, total: 11 }, ci: { status: 'failing', passedChecks: 9, totalChecks: 11 }, mergeableState: 'behind', hasConflicts: true }));
    assert.deepEqual(lines.filter(({ tone }) => tone === 'fail').map(({ label }) => label), ['Required CI failed', 'Branch is behind', 'Merge conflicts']);
});

test('the person row says whose turn it is', () => {
    const said = (approval) => statusLines(row({ approval: { ...row().approval, ...approval } })).find(({ key }) => key === 'approval').label;

    assert.equal(said({}), 'Waits for your review');
    assert.equal(said({ requestedReviewers: ['noor'] }), 'Waiting for noor');
    assert.equal(said({ requestedReviewers: ['noor'], isAskedOfYou: true }), 'Waits for your review');
    assert.equal(said({ isOwn: true }), 'You did not look at it yet');
    assert.equal(said({ isOwn: true, isReviewedByYou: true, selfReview: 'current' }), 'You did your self-review');
    assert.equal(said({ isOwn: true, selfReview: 'older' }), 'New commits since your self-review');
    assert.equal(said({ approvedBy: ['noor'] }), 'noor approved it');
    assert.equal(said({ changesRequestedBy: ['noor'] }), 'noor asked for changes');
});

test('the button to the review page says whose review it is and whether the pull request merged', () => {
    const own = { ...row().approval, isOwn: true };

    assert.equal(reviewPageLabel('open'), 'Open review');
    assert.equal(reviewPageLabel('open', row().approval), 'Open review');
    assert.equal(reviewPageLabel('open', own), 'Self-review');
    assert.equal(reviewPageLabel('open', { ...own, selfReview: 'older' }), 'Self-review');
    assert.equal(reviewPageLabel('open', { ...own, selfReview: 'current' }), 'See your self-review');
    assert.equal(reviewPageLabel('merged', own), 'See the review');
});

test('a draft shows its checks and that nobody reviews it', () => {
    assert.deepEqual(statusLines(row({ isDraft: true })).map(({ label }) => label), ['CI passed', 'Draft: nobody reviews it yet']);
    assert.equal(rowSummary(row({ isDraft: true })).text, 'Draft · CI passed');
});

test('a row under several pull requests says who approved and how many optional CI failed', () => {
    assert.deepEqual(rowSummary(row({ optionalFailures: ['a'], approval: { ...row().approval, isReviewedByYou: true } })), { text: 'You approved it · 1 optional failed', tone: 'ok' });
});

test('a CI answer without a per-check list shows that answer', () => {
    const line = (status) => statusLines(row({ requiredChecks: null, ci: { status, passedChecks: 0, totalChecks: 0 } }))[0];
    assert.deepEqual([line('passing'), line('failing'), line('running')].map(({ label, note }) => [label, note]), [['CI passed', undefined], ['CI failed', undefined], ['CI is running', undefined]]);
    assert.equal(statusLines(row({ requiredChecks: null, ci: null }))[0].label, 'No CI');
});

test('the review names what it still needs from Yak or from a person', () => {
    const status = (key, tone, counts = {}, hasOpenQuestion = false) => ({ key, tone, counts: { done: 0, total: 3, questions: 0, stuck: 0, replies: 0, toFix: 0, newCommits: 0, round: 1, retries: 0, asked: 0, ...counts }, at: null, reason: null, blockers: [], people: { approvedBy: [], isAsked: false, askedAt: null, approvalsNeeded: null, canAssign: false, replyTo: [], isDecline: false }, hasOpenQuestion });
    const review = (reviewStatus) => statusLines(row({ reviewStatus })).find(({ key }) => key === 'yak-review');

    assert.deepEqual(review(status('fixing', 'work', { done: 1 })), { key: 'yak-review', tone: 'running', label: 'Fixing 2 of 3', note: 'Round 1', by: 'yak' });
    assert.deepEqual(review(status('needs_you', 'you', { questions: 1 })), { key: 'yak-review', tone: 'fail', label: '1 question for you', note: undefined, by: 'yak' });
    assert.equal(review(status('ready', 'good')).label, 'Yak checked it');
    assert.equal(review(status('blocked', 'you', { toFix: 2 })).label, 'Yak checked it: 2 to fix');
});

test('open findings on a checked pull request never read as nothing found', () => {
    const reviewStatus = { key: 'reviewed', tone: 'idle', counts: { done: 0, total: 0, toFix: 0, replies: 0, questions: 0, stuck: 0, round: 1 }, blockers: [{ kind: 'findings', name: null }], people: { approvedBy: [], replyTo: [] } };

    assert.equal(statusLines(row({ reviewStatus })).find(({ key }) => key === 'yak-review').label, 'Yak checked it: findings open');
    assert.equal(rowSummary(row({ reviewStatus })).text, 'Yak found problems · you did not review it');
});

test('a row of a list keeps running CI and a request for changes over what Yak found', () => {
    const reviewStatus = { key: 'ready', tone: 'good', counts: { toFix: 0 }, blockers: [] };

    assert.equal(rowSummary(row({ reviewStatus, requiredChecks: null, ci: { status: 'pending', passedChecks: 1, totalChecks: 2 } })).text, 'CI is running');
    assert.deepEqual(rowSummary(row({ reviewStatus, approval: { ...row().approval, changesRequestedBy: ['noor'] } })), { text: 'noor asked for changes', tone: 'fail' });
});

test('a needed approval still shows after a push on a self-review', () => {
    const reviewStatus = { key: 'reviewed', tone: 'idle', counts: {}, blockers: [{ kind: 'approval', name: null }], people: { approvedBy: [], replyTo: [], canAssign: false } };
    const lines = statusLines(row({ reviewStatus, approval: { ...row().approval, isOwn: true, selfReview: 'older' } }));

    assert.equal(lines.find(({ key }) => key === 'approval').label, 'Approval needed');
});

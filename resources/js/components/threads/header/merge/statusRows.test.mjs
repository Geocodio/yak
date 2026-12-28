import assert from 'node:assert/strict';
import { test } from 'node:test';
import { rowSummary, statusLines } from './statusRows.ts';

const row = (overrides = {}) => ({ isDraft: false, ci: { status: 'passing', passedChecks: 11, totalChecks: 11 }, requiredChecks: { passed: 11, total: 11 }, optionalFailures: [], yakReview: { status: 'none' }, mergeableState: 'clean', hasConflicts: false, approval: { approvedBy: [], changesRequestedBy: [], requestedReviewers: [], isReviewedByYou: false, canMarkReviewed: false }, state: 'open', ...overrides });

test('a clean pull request reads as checks passed, approved and no conflicts', () => {
    const lines = statusLines(row({ approval: { ...row().approval, isReviewedByYou: true } }));
    assert.deepEqual(lines.map(({ label, note }) => [label, note]), [['Checks passed', '11 of 11 required'], ['Approved by you', undefined], ['No conflicts', undefined]]);
});

test('an optional failure is a muted row with the Optional chip', () => {
    const lines = statusLines(row({ optionalFailures: ['Security audit'] }));
    assert.deepEqual(lines[1], { key: 'optional-Security audit', tone: 'muted', label: 'Security audit failed', chip: 'Optional' });
});

test('failing required checks, a behind branch and conflicts show as failures', () => {
    const lines = statusLines(row({ requiredChecks: { passed: 9, total: 11 }, ci: { status: 'failing', passedChecks: 9, totalChecks: 11 }, mergeableState: 'behind', hasConflicts: true }));
    assert.deepEqual(lines.filter(({ tone }) => tone === 'fail').map(({ label }) => label), ['Required checks failing', 'Branch is behind', 'Merge conflicts']);
});

test('the author who cannot approve gets Mark reviewed', () => {
    const line = statusLines(row({ approval: { ...row().approval, canMarkReviewed: true } })).find(({ key }) => key === 'approval');
    assert.equal(line.action, 'mark_reviewed');
});

test('a draft shows its checks and that nobody reviews it', () => {
    assert.deepEqual(statusLines(row({ isDraft: true })).map(({ label }) => label), ['Checks passed', 'Draft: nobody reviews it yet']);
    assert.equal(rowSummary(row({ isDraft: true })).text, 'Draft · checks passed');
});

test('a row under several pull requests says who approved and how many optional checks failed', () => {
    assert.deepEqual(rowSummary(row({ optionalFailures: ['a'], approval: { ...row().approval, isReviewedByYou: true } })), { text: 'You approved · 1 optional failed', tone: 'ok' });
});

test('a CI answer without a per-check list shows that answer', () => {
    const line = (status) => statusLines(row({ requiredChecks: null, ci: { status, passedChecks: 0, totalChecks: 0 } }))[0];
    assert.deepEqual([line('passing'), line('failing'), line('running')].map(({ label, note }) => [label, note]), [['Checks passed', undefined], ['Checks failed', undefined], ['Checks running', undefined]]);
    assert.equal(statusLines(row({ requiredChecks: null, ci: null }))[0].label, 'No checks');
});

test('the review names what it still needs from Yak or from a person', () => {
    const status = (key, tone, counts = {}, hasOpenQuestion = false) => ({ key, tone, counts: { done: 0, total: 3, questions: 0, stuck: 0, replies: 0, toFix: 0, newCommits: 0, round: 1, retries: 0, asked: 0, ...counts }, at: null, reason: null, blockers: [], hasOpenQuestion });
    const review = (reviewStatus) => statusLines(row({ reviewStatus })).find(({ key }) => key === 'yak-review');

    assert.deepEqual(review(status('fixing', 'work', { done: 1 })), { key: 'yak-review', tone: 'running', label: 'Fixing 2 of 3', note: 'Round 1' });
    assert.deepEqual(review(status('needs_you', 'you', { questions: 1 })), { key: 'yak-review', tone: 'fail', label: '1 question for you', note: undefined });
    assert.equal(review(status('ready', 'good')), undefined);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { recommendedAnswers, reviewStateOf, roundLine } from './reviewAddress.ts';

const step = (id, recommended, extra = {}) => ({ id, label: id, question: 'q', why: null, isNew: false, removedReason: null, multiSelect: false, options: [{ label: 'A', description: '', recommended: recommended === 'A' }, { label: 'B', description: '', recommended: recommended === 'B' }], answer: null, finding: null, ...extra });

test('takes the recommendation of every open step nobody answered', () => {
    const steps = [step('s1', 'B'), step('s2', 'A', { answer: { choices: ['B'], other: null, byName: 'Jane', at: '' } }), step('s3', 'A', { removedReason: 'gone' }), step('s4', null)];

    assert.deepEqual(recommendedAnswers(steps), { count: 1, answers: { s1: { choices: ['B'], other: null } } });
});

test('says what a round did', () => {
    const round = { id: 1, at: '', pullRequest: { number: 219, repo: 'acme/app', url: '' }, tier: 'quick', state: 'skipped', sha: '1f2e3d0', testsPassed: true, fixed: 2, skipped: 1, open: 0, isQuick: true };

    assert.equal(roundLine(round), 'Applied 2 fixes to #219 · 1 skipped · in 1f2e3d0 · tests pass');
    assert.equal(roundLine({ ...round, isQuick: false, state: 'requested', pullRequest: { ...round.pullRequest, number: 214 }, fixed: 3, skipped: 0, open: 1 }), 'Addressed #214 · 3 fixed · 1 left · follow-up review requested');
});

test('words the review state of a pull request, worst first', () => {
    assert.equal(reviewStateOf(undefined), null);
    assert.equal(reviewStateOf({ isReviewed: false, openFindings: 0, mustFix: 0 }), null);
    assert.deepEqual(reviewStateOf({ isReviewed: true, openFindings: 3, mustFix: 2 }), { label: '2 must fix', tone: 'fail' });
    assert.deepEqual(reviewStateOf({ isReviewed: true, openFindings: 1, mustFix: 0 }), { label: '1 open finding', tone: 'warn' });
    assert.deepEqual(reviewStateOf({ isReviewed: true, openFindings: 0, mustFix: 0 }), { label: 'Reviewed, nothing open', tone: 'ok' });
});

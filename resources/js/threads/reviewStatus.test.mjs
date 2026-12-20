import assert from 'node:assert/strict';
import { test } from 'node:test';
import { reviewStatusText } from './reviewStatus.ts';

const counts = { done: 0, total: 0, questions: 0, stuck: 0, replies: 0, toFix: 0, newCommits: 0, round: 0 };
const words = (status) => Object.values(reviewStatusText({ tone: 'idle', at: null, reason: null, blockers: [], hasOpenQuestion: false, ...status, counts: { ...counts, ...status.counts } }, () => '14:00'));

test('names the item Yak is on, never one past the last', () => {
    assert.deepEqual(words({ key: 'fixing', counts: { done: 2, total: 5, round: 1 } }), ['Fixing 3 of 5', 'Round 1']);
    assert.equal(words({ key: 'fixing', counts: { done: 5, total: 5 } })[0], 'Fixing 5 of 5');
});

test('an open question shows while Yak works', () => {
    assert.deepEqual(words({ key: 'checking', hasOpenQuestion: true, counts: { questions: 1, round: 2 } }), ['Checking the fixes', '1 question for you']);
});

test('questions and stuck fixes read alone or together', () => {
    assert.equal(words({ key: 'needs_you', counts: { questions: 3 } })[0], '3 questions for you');
    assert.equal(words({ key: 'needs_you', counts: { stuck: 1 } })[0], '1 fix needs you');
    assert.equal(words({ key: 'needs_you', counts: { questions: 1, stuck: 2 } })[0], '3 need you');
});

test('says what is behind a question, a stuck fix, a pause and a clean review', () => {
    assert.equal(words({ key: 'needs_you', counts: { questions: 1, done: 5, total: 5 } })[1], 'Everything else is fixed and checked');
    assert.equal(words({ key: 'needs_you', counts: { questions: 1, done: 4, total: 5 } })[1], null);
    assert.equal(words({ key: 'needs_you', counts: { stuck: 1, round: 3, done: 5, total: 5 } })[1], 'Failed in 3 rounds');
    assert.equal(words({ key: 'paused', at: '2026-12-19T14:00:00Z', counts: { done: 2, total: 5 } })[1], '2 of 5 fixed · resets at 14:00');
    assert.equal(words({ key: 'ready', counts: { total: 5, round: 1 } })[1], '5 items settled in 1 round');
});

test('times come in the words of the reader', () => {
    assert.deepEqual(words({ key: 'paused', at: '2026-12-19T14:00:00Z' }), ['Paused at the usage limit', 'Resets at 14:00']);
    assert.deepEqual(words({ key: 'paused', at: '2026-12-19T14:00:00Z', reason: 'In another thread' }), ['Paused at the usage limit', 'In another thread']);
    assert.equal(words({ key: 'fixing', hasOpenQuestion: true, reason: 'In another thread', counts: { total: 2, questions: 1 } })[1], 'In another thread');
    assert.equal(words({ key: 'needs_you', reason: 'In another thread', counts: { stuck: 1, round: 3 } })[1], 'In another thread');
    assert.equal(words({ key: 'needs_you', reason: 'In another thread', counts: { questions: 1, done: 2, total: 2 } })[1], 'In another thread');
    assert.deepEqual(words({ key: 'unreviewed_commits', at: '2026-12-19T14:00:00Z', counts: { newCommits: 1 } }), ['New commits not reviewed', 'Next review at 14:00']);
});

test('reviewed names the first thing that is missing', () => {
    assert.deepEqual(words({ key: 'reviewed', blockers: [{ kind: 'teammate', name: 'Priya Shah' }, { kind: 'approval', name: null }] }), ['Reviewed', 'Waiting for Priya Shah']);
    assert.deepEqual(words({ key: 'reviewed', blockers: [{ kind: 'checks_running', name: null }] }), ['Reviewed', 'Waiting for CI']);
    assert.deepEqual(words({ key: 'reviewed' }), ['Reviewed', null]);
});

test('a merge conflict that Yak resolves has a title and no detail', () => {
    assert.deepEqual(words({ key: 'resolving', tone: 'work' }), ['Fixing a merge conflict', null]);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pullRequestsWords, pullRequestWords } from './phonePullRequest.ts';

const link = (state, ciStatus = 'passing') => ({ state, ciStatus });
const review = (key, tone, over = {}) => ({ key, tone, counts: { done: 0, total: 0, questions: 0, stuck: 0, replies: 0, toFix: 0, newCommits: 0, round: 0, retries: 0, asked: 0 }, at: null, reason: null, blockers: [], people: { approvedBy: [], isAsked: false, askedAt: null, approvalsNeeded: null, canAssign: false, replyTo: [], isDecline: false }, hasOpenQuestion: false, stop: null, ...over });

test('a pull request that ended says so, whatever its review says', () => {
    assert.deepEqual(pullRequestWords(link('merged'), { review: review('ready', 'good'), isMerging: true }), { text: 'Merged', tone: 'merged' });
    assert.deepEqual(pullRequestWords(link('closed', 'failing')), { text: 'Closed', tone: 'muted' });
});

test('an open pull request says what it waits for', () => {
    assert.deepEqual(pullRequestWords(link('open'), { review: review('ready', 'good') }), { text: 'Ready to merge', tone: 'ok' });
    assert.deepEqual(pullRequestWords(link('open'), { review: review('reviewing', 'work') }), { text: 'Yak is checking it', tone: 'info', isWorking: true });
    assert.deepEqual(pullRequestWords(link('open'), { review: review('reviewed', 'you', { blockers: [{ kind: 'conflict', name: null }] }) }), { text: 'Merge conflict', tone: 'fail' });
    assert.deepEqual(pullRequestWords(link('open', 'failing'), { review: review('reviewed', 'work', { blockers: [{ kind: 'checks', name: 'Audit', url: 'https://x', fix: { state: 'merged', number: 9, url: 'https://y', isAwaited: true } }] }) }), { text: 'Updating this branch', tone: 'info', isWorking: true });
    assert.deepEqual(pullRequestWords(link('open'), { review: review('needs_you', 'you', { counts: { ...review('ready', 'good').counts, questions: 2 } }) }), { text: '2 questions for you', tone: 'accent' });
    assert.deepEqual(pullRequestWords(link('open'), { isMerging: true, review: review('ready', 'good') }), { text: 'Merging', tone: 'info', isWorking: true });
    assert.deepEqual(pullRequestWords(link('draft')), { text: 'Draft', tone: 'muted' });
});

test('without a review that says something, the checks speak', () => {
    for (const quiet of [null, review('off', 'idle'), review('not_reviewed', 'idle')]) {
        assert.equal(pullRequestWords(link('open'), { review: quiet }).text, 'CI passed');
    }
    assert.equal(pullRequestWords(link('open', 'pending')).isWorking, true);
    assert.equal(pullRequestWords(link('open', 'failing')).tone, 'fail');
    assert.equal(pullRequestWords(link('open', 'no_answer')).tone, 'warn');
    assert.equal(pullRequestWords(link('open', 'none')).text, 'Open');
    assert.equal(pullRequestWords(link('open'), { isMergeable: true }).text, 'Ready to merge');
});

test('several pull requests say what a review of one of them waits for', () => {
    const links = [link('open', 'failing'), link('open')];
    const questions = review('needs_you', 'you', { counts: { ...review('ready', 'good').counts, questions: 2 } });
    assert.deepEqual(pullRequestsWords(links, { review: questions }), { text: '2 questions for you', tone: 'accent' });
    assert.equal(pullRequestsWords(links, { review: review('reviewing', 'work') }).text, 'CI failed on 1');
    assert.equal(pullRequestsWords([link('open', 'pending'), link('open')], { review: review('reviewing', 'work') }).text, 'Yak is checking it');
    // One that is ready says nothing about the others.
    assert.equal(pullRequestsWords([link('open'), link('open')], { review: review('ready', 'good') }).text, '2 open');
});

test('several pull requests say the worst of the open ones', () => {
    assert.deepEqual(pullRequestsWords([link('merged'), link('merged')]), { text: 'All merged', tone: 'merged' });
    assert.deepEqual(pullRequestsWords([link('merged')], { isMoreComing: true }), { text: '1 merged', tone: 'merged' });
    assert.equal(pullRequestsWords([link('open', 'failing'), link('open')]).text, 'CI failed on 1');
    assert.equal(pullRequestsWords([link('open', 'failing'), link('merged', 'failing')]).text, 'CI failed');
    assert.equal(pullRequestsWords([link('open', 'pending'), link('open')]).text, 'CI is running');
    assert.deepEqual(pullRequestsWords([link('open'), link('merged')]), { text: '1 open, 1 merged', tone: 'ok' });
    assert.equal(pullRequestsWords([link('closed'), link('merged')]).tone, 'muted');
    assert.equal(pullRequestsWords([link('open')], { isMerging: true }).text, 'Merging');
});

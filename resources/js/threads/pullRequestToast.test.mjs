import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pullRequestToast, stateBefore } from './pullRequestToast.ts';

const pr = { number: 128, url: 'https://github.com/acme/app/pull/128' };

test('says the PR is open once the opening ends with a pull request', () => {
    assert.deepEqual(pullRequestToast('opening', null, pr, null), { kind: 'open', number: 128, url: pr.url });
});

test('says a co-owner must approve when the opening ends held', () => {
    assert.deepEqual(pullRequestToast('opening', 'held', null, null), { kind: 'held' });
});

test('gives the reason when the opening fails', () => {
    assert.deepEqual(pullRequestToast('opening', 'failed', null, 'GitHub said: nope'), { kind: 'failed', reason: 'GitHub said: nope' });
    assert.deepEqual(pullRequestToast('opening', 'failed', pr, 'GitHub said: nope'), { kind: 'failed', reason: 'GitHub said: nope' });
});

test('stays quiet while opening and for states it did not watch begin', () => {
    assert.equal(pullRequestToast('opening', 'opening', null, null), null);
    assert.equal(pullRequestToast(null, null, pr, null), null);
    assert.equal(pullRequestToast('failed', null, null, null), null);
});

test('gives the reason when the page first sees the opening already failed', () => {
    assert.deepEqual(pullRequestToast(null, 'failed', null, 'GitHub said: nope'), { kind: 'failed', reason: 'GitHub said: nope' });
});

test('a thread switch onto a failed opening compares against itself and stays quiet', () => {
    const was = stateBefore('thread-a', null, 'thread-b', 'failed');
    assert.equal(pullRequestToast(was, 'failed', null, 'old failure'), null);
});

test('the same thread keeps its previous state', () => {
    assert.equal(stateBefore('thread-a', 'opening', 'thread-a', 'failed'), 'opening');
    assert.equal(stateBefore('thread-a', null, 'thread-a', 'failed'), null);
});

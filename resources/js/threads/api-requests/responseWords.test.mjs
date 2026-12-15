import assert from 'node:assert/strict';
import { test } from 'node:test';
import { announce, sizeWords, stateWords, statusWords, threadClosedWords } from './responseWords.ts';

const answered = { state: 'answered', method: 'GET', status: 200, durationMs: 84, codeFingerprint: 'a', isBodyCut: false, bodyBytes: 10, cutBytes: 0, sentAt: null };
const request = { method: 'GET' };
const context = { threadFingerprint: 'a', isTurnRunning: false };
const words = (response, requestOverride = request, contextOverride = {}) => stateWords({ ...answered, ...response }, requestOverride, { ...context, ...contextOverride });

test('the waiting and failure sentences', () => {
    assert.equal(words({ state: 'waiting' }).text, 'Waking your preview. Your request is sent when the app answers.');
    assert.equal(words({ state: 'queued' }).text, 'Waiting for a free sandbox.');
    assert.equal(words({ state: 'failed', status: null, error: 'No answer after 100 seconds.' }).text, 'No answer after 100 seconds.');
    assert.equal(words({ state: 'failed', status: null, error: null }).text, 'The request failed.');
    assert.equal(threadClosedWords, 'This thread is closed. You can read the responses, but not send.');
    assert.equal(words({ state: 'failed', status: null }, request, { isSandboxRemoved: true }).text, 'Restoring starts with fresh data, so old ids may not work.');
});

test('sending shows the elapsed time', () => {
    assert.equal(words({ state: 'sending', sentAt: '2026-12-14T10:00:00Z' }, request, { nowMs: Date.parse('2026-12-14T10:00:12Z') }).text, 'Sending, 12 seconds');
    assert.equal(words({ state: 'sending', sentAt: '2026-12-14T10:00:00Z' }, request, { nowMs: Date.parse('2026-12-14T10:00:01Z') }).text, 'Sending, 1 second');
});

test('the code fingerprint sentences', () => {
    assert.deepEqual(words({ codeFingerprint: 'b' }), { text: 'The code changed after this was sent. Send it again to check the current code.', isStale: true });
    assert.equal(words({}, request, { isTurnRunning: true }).text, 'Yak is changing the code. This response may come from unfinished work.');
    assert.equal(words({}, request, { isSameAsBefore: true }).text, 'Same response as before the code change. If you expected a difference, the app may have answered from a cache, or it may not have reloaded.');
    assert.deepEqual(words({}), { text: '', isStale: false });
});

test('a null fingerprint on either side is never stale', () => {
    assert.equal(words({ codeFingerprint: null }).isStale, false);
    assert.equal(words({ codeFingerprint: 'b' }, request, { threadFingerprint: null }).isStale, false);
});

test('a cut body says how much is shown', () => {
    assert.equal(words({ isBodyCut: true, bodyBytes: 6.4 * 1024 * 1024, cutBytes: 6.4 * 1024 * 1024 - 1048576 }).text, 'Showing the first 1 MB of 6.4 MB.');
});

test('sizes and the announcement', () => {
    assert.equal(sizeWords(1), '1 byte');
    assert.equal(sizeWords(512), '512 bytes');
    assert.equal(sizeWords(2048), '2 KB');
    assert.equal(sizeWords(1048576), '1 MB');
    assert.equal(sizeWords(1048575), '1 MB');
    assert.equal(announce({ status: 422, durationMs: 84 }), '422, 84 milliseconds');
});

test('a status in words', () => {
    assert.equal(statusWords(200), '200 OK');
    assert.equal(statusWords(422), '422 Unprocessable Content');
    assert.equal(statusWords(299), '299');
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { announce, sizeWords, stateWords, statusWords, threadClosedWords } from './responseWords.ts';

const answered = { state: 'answered', method: 'GET', status: 200, durationMs: 84, codeFingerprint: 'a', isBodyCut: false, bodyBytes: 10, cutBytes: 0, sentAt: null };
const request = { method: 'GET' };
const context = { threadFingerprint: 'a', isTurnRunning: false };
const words = (response, requestOverride = request, contextOverride = {}) => stateWords({ ...answered, ...response }, requestOverride, { ...context, ...contextOverride });

test('the waiting and failure sentences', () => {
    assert.equal(words({ state: 'waiting' }).text, 'Waking your preview. Your request is sent when the app answers.');
    assert.equal(words({ state: 'queued' }).text, 'Waiting for the requests sent before it.');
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
    assert.deepEqual(words({ codeFingerprint: 'b' }), { text: 'The code changed after this was sent. Send it again to check the current code.', isStale: true, cutText: '' });
    assert.equal(words({}, request, { isTurnRunning: true }).text, 'Yak is changing the code. This response may come from unfinished work.');
    assert.equal(words({}, request, { isSameAsBefore: true }).text, 'Same response as before the code change. If you expected a difference, the app may have answered from a cache, or it may not have reloaded.');
    assert.deepEqual(words({}), { text: '', isStale: false, cutText: '' });
});

test('a null fingerprint on either side is never stale', () => {
    assert.equal(words({ codeFingerprint: null }).isStale, false);
    assert.equal(words({ codeFingerprint: 'b' }, request, { threadFingerprint: null }).isStale, false);
});

test('a cut body says how much is shown', () => {
    const cut = { isBodyCut: true, bodyBytes: 6.4 * 1024 * 1024, cutBytes: 6.4 * 1024 * 1024 - 1048576 };
    assert.equal(words(cut).cutText, 'Showing the first 1 MB of 6.4 MB.');
    // The cut sentence stays next to the code sentences.
    assert.equal(words({ ...cut, codeFingerprint: 'b' }).cutText, 'Showing the first 1 MB of 6.4 MB.');
    assert.equal(words(cut, request, { isTurnRunning: true }).cutText, 'Showing the first 1 MB of 6.4 MB.');
    assert.equal(words({ state: 'canceled', error: 'Canceled. The app may still have done the work.' }).text, 'Canceled. The app may still have done the work.');
    assert.equal(words({ state: 'canceled', error: null }).text, 'Canceled.');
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

test('a key or timeout failure is told by its sentence, and a 403 names the key', async () => {
    const { isKeyFailure, isTimeout, keyWords, askWhyMessage } = await import('./responseWords.ts');
    const failed = (error, errorKind = null) => ({ state: 'failed', error, errorKind, status: null, method: 'POST', path: '/v2/x', sentAt: '2026-03-02T09:31:00+00:00', createdAt: '2026-03-02T09:30:00+00:00' });

    assert.equal(isTimeout(failed('No answer after 5 minutes. The app may still have done the work.', 'timeout')), true);
    assert.equal(isTimeout(failed('No answer after elsewhere', null)), false);
    assert.equal(isKeyFailure(failed('The test key could not be made. The command exited with code 3.', 'key')), true);
    assert.equal(keyWords({ state: 'answered', status: 403, keyLabel: 'Lists key' }), 'The API answered 403 for the key Lists key.');
    assert.equal(keyWords({ state: 'answered', status: 403, keyLabel: null }), null);
    assert.equal(keyWords({ state: 'answered', status: 404, keyLabel: 'Lists key' }), null);
    assert.equal(askWhyMessage(failed('No answer after 5 minutes.')), 'Why did POST /v2/x fail? I sent it at 2026-03-02T09:31:00+00:00. No answer after 5 minutes.');
    assert.equal(askWhyMessage({ ...failed(null), state: 'answered', status: 503 }), 'Why did POST /v2/x fail? I sent it at 2026-03-02T09:31:00+00:00. It answered 503.');
});

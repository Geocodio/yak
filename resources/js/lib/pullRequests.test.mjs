import assert from 'node:assert/strict';
import { test } from 'node:test';
import { openPullRequests, pullRequestLabel, pullRequestStatusText, pullRequestSummary } from './pullRequests.ts';

const pr = (number, state = 'open', ciStatus = 'passing') => ({ number, url: `https://github.com/acme/app/pull/${number}`, state, ciStatus, repo: 'acme/app' });

test('only open and draft pull requests open, in the order given', () => {
    const urls = [];
    const result = openPullRequests([pr(3), pr(1, 'merged'), pr(2, 'draft'), pr(4, 'closed')], (url) => urls.push(url));
    assert.deepEqual(urls, [pr(3).url, pr(2).url]);
    assert.deepEqual(result, { opened: 2, blocked: 0 });
});

test('a refused tab is counted as blocked', () => {
    let calls = 0;
    const result = openPullRequests([pr(1), pr(2), pr(3)], () => (calls++ === 0 ? {} : null));
    assert.deepEqual(result, { opened: 1, blocked: 2 });
});

test('the iPhone app opens the first pull request only', () => {
    globalThis.window = { open: () => null };
    try {
        assert.deepEqual(openPullRequests([pr(1)]), { opened: 0, blocked: 1 });
        globalThis.webkit = { messageHandlers: { yakApp: { postMessage: () => {} } } };
        assert.deepEqual(openPullRequests([pr(1)]), { opened: 1, blocked: 0 });
        assert.deepEqual(openPullRequests([pr(1), pr(2), pr(3)]), { opened: 1, blocked: 2 });
    } finally {
        delete globalThis.window;
        delete globalThis.webkit;
    }
});

test('status text names the state and the checks of a live pull request only', () => {
    assert.equal(pullRequestStatusText(pr(1, 'open', 'failing')), 'Open, checks failed');
    assert.equal(pullRequestStatusText(pr(1, 'open', 'none')), 'Open');
    assert.equal(pullRequestStatusText(pr(1, 'open', 'no_answer')), 'Open, no answer from CI');
    assert.equal(pullRequestStatusText(pr(1, 'merged', 'passing')), 'Merged');
});

test('summary and label', () => {
    assert.equal(pullRequestSummary([pr(1), pr(2), pr(3, 'merged')]), '2 open, 1 merged');
    assert.equal(pullRequestLabel(pr(7), false), '#7');
    assert.equal(pullRequestLabel(pr(7), true), 'acme/app#7');
});

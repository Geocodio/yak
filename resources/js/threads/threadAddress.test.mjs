import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isOtherThread } from './threadAddress.ts';

const current = 'https://yak.test/threads/abc123?run=4#changes';

test('the page of another thread, also as a path and with a query', () => {
    assert.equal(isOtherThread('https://yak.test/threads/def456', current), true);
    assert.equal(isOtherThread('/threads/def456?log=2#turn-1', current), true);
    assert.equal(isOtherThread('/threads/def456', 'https://yak.test/'), true);
});

test('not the open thread, a page under a thread, another page or another site', () => {
    for (const href of ['/threads/abc123', '#files', '/threads/def456/files/1', '/threads/new', '/threads/log', '/threads/list', '/threads/', '/repos', 'https://other.test/threads/def456', 'mailto:jane@example.com']) {
        assert.equal(isOtherThread(href, current), false, href);
    }
});

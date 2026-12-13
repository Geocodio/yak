import assert from 'node:assert/strict';
import { test } from 'node:test';
import { toolWords } from './toolWords.ts';

test('a tool name reads as words', () => {
    assert.equal(toolWords('comment_on_issue'), 'Comment on issue');
    assert.equal(toolWords('commentOnIssue'), 'Comment on issue');
    assert.equal(toolWords('read-invoice'), 'Read invoice');
    assert.equal(toolWords('search'), 'Search');
    assert.equal(toolWords('__'), '__');
});

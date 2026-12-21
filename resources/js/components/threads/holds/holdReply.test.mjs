import assert from 'node:assert/strict';
import { test } from 'node:test';
import { answeredWord, holdReply, scopeLabel } from './holdReply.ts';

test('each answer sends its exact reply', () => {
    assert.equal(holdReply('allow_once', null), 'Go on');
    assert.equal(holdReply('dont_allow', null), "Don't do that.");
    assert.equal(holdReply('allow_similar', 'push to yak/fix-ci'), 'For the rest of this thread you may push to yak/fix-ci.');
});

test('the scope of allow similar is trimmed, loses one full stop and starts lower-case, as the server stores it', () => {
    assert.equal(holdReply('allow_similar', '  Push to branches that start with yak/.  '), 'For the rest of this thread you may push to branches that start with yak/.');
});

test('the scope shows with a capital first letter', () => {
    assert.equal(scopeLabel('push to yak/fix-ci'), 'Push to yak/fix-ci');
});

test('an answered step says how it was answered', () => {
    assert.equal(answeredWord('allow_once'), 'Allowed once');
    assert.equal(answeredWord('allow_similar'), 'Allowed in this thread');
    assert.equal(answeredWord('dont_allow'), 'Not allowed');
    assert.equal(answeredWord('replied'), 'Replied');
});

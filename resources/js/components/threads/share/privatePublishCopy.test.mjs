import assert from 'node:assert/strict';
import { test } from 'node:test';
import { privatePublishCopy } from './privatePublishCopy.ts';

test('the confirmation of a public repo says that the pull request is public, in the question, the text and the button', () => {
    const copy = privatePublishCopy(true);

    assert.match(copy.title, /public pull request/);
    assert.match(copy.message, /the pull request is public/);
    assert.equal(copy.confirmLabel, 'Open public pull request anyway');
});

test('the confirmation of another repo keeps its words', () => {
    assert.deepEqual(privatePublishCopy(false), {
        title: 'Open a pull request from a private thread?',
        message: 'This thread is private. Opening a pull request publishes its branch and a description written from the private conversation to GitHub.',
        confirmLabel: 'Open PR anyway',
    });
});

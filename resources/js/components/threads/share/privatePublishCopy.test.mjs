import assert from 'node:assert/strict';
import { test } from 'node:test';
import { privatePublishCopy } from './privatePublishCopy.ts';

test('the question names the push and never a pull request, because moving a thread opens none', () => {
    for (const copy of [privatePublishCopy(true), privatePublishCopy(false)]) {
        assert.equal(copy.confirmLabel, 'Push the branch');
        assert.doesNotMatch(`${copy.title} ${copy.message}`, /pull request/i);
    }
});

test('only the question of a public repo says that anyone can read the code', () => {
    assert.match(privatePublishCopy(true).message, /repo is public.*anyone can read/);
    assert.doesNotMatch(privatePublishCopy(false).message, /public|anyone/);
});

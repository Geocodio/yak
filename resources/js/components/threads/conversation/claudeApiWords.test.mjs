import assert from 'node:assert/strict';
import { test } from 'node:test';
import { claudeBackWords, retryingWords } from './claudeApiWords.ts';

test('says why Claude does not answer and which try this is', () => {
    assert.equal(retryingWords({ cause: 'overloaded', attempt: 4, maxRetries: 10 }), 'Claude is overloaded. Trying again (4 of 10)');
});

test('says how long Claude was away, and only that Yak reconnected when it was not', () => {
    assert.equal(claudeBackWords({ cause: 'overloaded', seconds: 20 }).reason, 'Claude’s API was overloaded for 1 minute.');
    assert.equal(claudeBackWords({ cause: 'unreachable', seconds: 900 }).reason, 'Claude’s API could not be reached for 15 minutes.');
    assert.equal(claudeBackWords({ cause: 'reconnected', seconds: 4 }).title, 'Yak reconnected to Claude');
});

import assert from 'node:assert/strict';
import test from 'node:test';
import { familySentence, subThreadState } from './threadRowState.ts';

const pullRequest = (state = 'open', ciStatus = 'passing') => ({ number: 7, url: '#', state, ciStatus, repo: 'acme/app', additions: 1, deletions: 1, changedFiles: 1 });
const row = (fields = {}) => ({ status: 'stopped', needsYouReason: null, isFailed: false, pullRequests: [], children: [], ...fields });

test('a sub-thread shows the same state as its line on the board', () => {
    assert.equal(subThreadState(row({ stackState: 'working', pullRequests: [pullRequest()] })), 'working');
    assert.equal(subThreadState(row({ stackState: 'done', pullRequests: [pullRequest()] })), 'ready');
    assert.equal(subThreadState(row({ stackState: 'waiting', pullRequests: [pullRequest('open', 'pending')] })), 'checks');
    assert.equal(subThreadState(row({ stackState: 'done', pullRequests: [pullRequest('open', 'failing')] })), 'failed');
    assert.equal(subThreadState(row({ stackState: 'closed', pullRequests: [pullRequest('merged')] })), 'merged');
    assert.equal(subThreadState(row({ stackState: 'closed' })), 'closed');
    assert.equal(subThreadState(row({ stackState: 'done', needsYouReason: 'question', pullRequests: [pullRequest()] })), 'needs_you');
    assert.equal(subThreadState(row({ stackState: 'failed' })), 'failed');
    assert.equal(subThreadState(row({ stackState: 'queued' })), 'waiting');
    assert.equal(subThreadState(row({})), 'waiting');
});

test('the main row says what its family does now', () => {
    const children = [row({ stackState: 'working' }), row({ stackState: 'done' })];

    assert.equal(familySentence(row({ children })), '1 sub-thread working');
    assert.equal(familySentence(row({ children: [row({ stackState: 'starting' }), row({ stackState: 'starting' })] })), 'Starting 2 sub-threads');
    assert.equal(familySentence(row({ pullRequests: [pullRequest(), pullRequest()] })), '2 pull requests to review');
    assert.equal(familySentence(row({ pullRequests: [pullRequest('merged'), pullRequest('draft')] })), '1 pull request to review');
    assert.equal(familySentence(row({ pullRequests: [pullRequest('merged'), pullRequest('merged')] })), 'All merged');
    assert.equal(familySentence(row({ pullRequests: [pullRequest('merged'), pullRequest('closed')] })), 'Pull requests closed');
    assert.equal(familySentence(row({ children: [row({ stackState: 'done' })] })), '1 sub-thread done');
    assert.equal(familySentence(row({ pullRequests: [pullRequest()] })), null);
});

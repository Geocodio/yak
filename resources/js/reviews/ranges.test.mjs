import assert from 'node:assert/strict';
import { test } from 'node:test';
import { commitsOf, nextUnviewed, sinceReview } from './ranges.ts';

const commit = (sha, parentSha) => ({ sha, title: sha, at: '', author: '', parentSha });
const pull = { headSha: 'c', commits: [commit('a', null), commit('b', 'a'), commit('c', 'b')] };

test('the commits after a review', () => {
    assert.equal(sinceReview(pull, null), null);
    assert.equal(sinceReview(pull, 'c'), null);
    assert.deepEqual(sinceReview(pull, 'a'), { kind: 'since', from: 'a', commits: 2 });
    assert.deepEqual(sinceReview(pull, 'gone'), { kind: 'since', from: 'gone', commits: null });
});

test('a range compares two commits', () => {
    assert.equal(commitsOf({ kind: 'all' }, 'c'), null);
    assert.deepEqual(commitsOf(sinceReview(pull, 'a'), 'c'), { from: 'a', head: 'c' });
    assert.deepEqual(commitsOf({ kind: 'commit', commit: pull.commits[1] }, 'c'), { from: 'a', head: 'b' });
});

test('the next file is the next one that is not viewed, and starts again at the top', () => {
    const viewed = (path) => path === 'b';
    assert.equal(nextUnviewed(['a', 'b', 'c'], viewed, 'a'), 'c');
    assert.equal(nextUnviewed(['a', 'b', 'c'], viewed, 'c'), 'a');
    assert.equal(nextUnviewed(['a', 'b'], viewed, 'a'), null);
    assert.equal(nextUnviewed([], viewed, null), null);
});

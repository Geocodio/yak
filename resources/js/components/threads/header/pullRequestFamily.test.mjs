import assert from 'node:assert/strict';
import { test } from 'node:test';
import { pullRequestFamily } from './pullRequestFamily.ts';

const link = (number, state = 'open') => ({ number, url: `https://github.com/acme/app/pull/${number}`, state });
const page = (over) => pullRequestFamily({ isSubThread: false, familyPullRequests: [], pullRequest: null, rows: [], ...over });

test('a thread without pull requests has nothing to show', () => {
    assert.deepEqual(page({ rows: [{ pullRequest: null, state: 'working' }] }).only, null);
    assert.equal(page({}).isFamily, false);
});

test('the only pull request can be the one of a sub-thread', () => {
    assert.deepEqual(page({ familyPullRequests: [link(7, 'draft')], rows: [{ pullRequest: link(7), state: 'ready' }] }).only, link(7));
    assert.deepEqual(page({ familyPullRequests: [link(7)], pullRequest: link(7) }).only, link(7));
});

test('work that has no pull request yet makes a list of one', () => {
    const { isFamily, only, withoutPullRequest } = page({ familyPullRequests: [link(7, 'merged')], rows: [{ pullRequest: link(7), state: 'merged' }, { pullRequest: null, state: 'working' }, { pullRequest: null, state: 'closed' }] });
    assert.deepEqual([isFamily, only, withoutPullRequest.length], [true, null, 1]);
});

test('a sub-thread speaks for itself only', () => {
    assert.deepEqual(page({ isSubThread: true, familyPullRequests: [link(7), link(12)], pullRequest: link(7) }), { withoutPullRequest: [], isFamily: false, only: link(7) });
    assert.equal(page({ isSubThread: true, familyPullRequests: [link(12)] }).only, null);
});

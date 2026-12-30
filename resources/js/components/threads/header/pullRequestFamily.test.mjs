import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mergeMenuOf, pullRequestFamily } from './pullRequestFamily.ts';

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

test('a pull request leads to the sub-thread that has it', () => {
    const { threadIdOf } = page({ familyPullRequests: [link(7), link(12)], rows: [{ pullRequest: link(7), state: 'ready', threadId: 'cd000001' }] });
    assert.equal(threadIdOf(link(7).url), 'cd000001');
    assert.equal(threadIdOf(link(12).url), null);
});

test('a sub-thread speaks for itself only', () => {
    const { withoutPullRequest, isFamily, only } = page({ isSubThread: true, familyPullRequests: [link(7), link(12)], pullRequest: link(7) });
    assert.deepEqual({ withoutPullRequest, isFamily, only }, { withoutPullRequest: [], isFamily: false, only: link(7) });
    assert.equal(page({ isSubThread: true, familyPullRequests: [link(12)] }).only, null);
});

test('Merge elsewhere on the page opens the menu that the header has', () => {
    const menu = (family, over) => mergeMenuOf({ isFamily: false, only: null, ...family }, { isDesktop: true, canDrive: true, isThreadOpen: true, pullRequest: null, ...over });
    const own = { pullRequest: link(7) };

    assert.equal(menu({ isFamily: true }), 'thread-header-pull-requests');
    assert.equal(menu({ only: link(7) }, own), 'view-pull-request');
    assert.equal(menu({ only: link(7) }, { ...own, isDesktop: false }), 'phone-pull-request');
    assert.equal(menu({ isFamily: true }, { isDesktop: false }), 'phone-pull-request');
});

test('where the header has no menu, Merge opens the one over the review bar, and there is none for a viewer or without the bar', () => {
    const menu = (over) => mergeMenuOf({ isFamily: false, only: link(7) }, { isDesktop: true, canDrive: true, isThreadOpen: true, pullRequest: link(7), ...over });

    for (const over of [{ isIdea: true }, { isIdea: true, isDesktop: false }, { pullRequest: null }]) {
        assert.equal(menu({ ...over, hasBar: true }), 'review-bar-pull-requests');
    }
    assert.equal(menu({ hasBar: true }), 'view-pull-request');
    assert.equal(menu({ canDrive: false, hasBar: true }), null);
    assert.equal(menu({ isIdea: true }), null);
    assert.equal(menu({ isThreadOpen: false }), null);
    assert.equal(menu({ isThreadOpen: false, isDesktop: false }), 'phone-pull-request');
    assert.equal(menu({ pullRequest: null }), null);
    assert.equal(menu({ pullRequest: link(7, 'closed') }), null);
});

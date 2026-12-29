import assert from 'node:assert/strict';
import { test } from 'node:test';
import { headerViews } from './headerViews.ts';

const views = ['preview', 'files', 'terminal', 'agents', 'review'].map((id) => ({ id }));
const split = (state) => {
    const { tabs, others } = headerViews(views, { openId: null, changedFiles: 0, reviews: [], ...state });

    return [tabs, others].map((list) => list.map(({ id }) => id).join(' '));
};

test('a new thread has a tab for Preview and Terminal and nothing else', () => {
    assert.deepEqual(split({}), ['preview terminal', 'files agents review']);
});

test('Files gets its tab with the first changed file, and Review with the first review', () => {
    assert.deepEqual(split({ changedFiles: 1, reviews: ['not_reviewed'] }), ['preview files terminal', 'agents review']);
    assert.deepEqual(split({ changedFiles: 1, reviews: ['reviewing'] }), ['preview files terminal review', 'agents']);
});

test('one review with something to see is enough, and one that is over has nothing', () => {
    assert.deepEqual(split({ reviews: ['merged', 'needs_you'] }), ['preview terminal review', 'files agents']);
    assert.deepEqual(split({ reviews: ['merged', 'closed', 'off', 'skipped'] }), ['preview terminal', 'files agents review']);
});

test('an open view keeps its tab, in its usual place', () => {
    assert.deepEqual(split({ openId: 'agents', reviews: ['ready'] }), ['preview terminal agents review', 'files']);
});

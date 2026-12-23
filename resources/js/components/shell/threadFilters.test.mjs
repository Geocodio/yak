import assert from 'node:assert/strict';
import { test } from 'node:test';
import { NO_FILTERS, narrowList, pageFacets, readFilters } from './threadFilters.ts';

const pullRequest = (state, ciStatus = 'passing') => ({ state, ciStatus });
const row = (id, viewerState, extra = {}) => ({ id, viewerState, group: 'today', isUnread: false, pullRequests: [], ...extra });
const data = {
    starred: [],
    needsYou: [row('ask', 'needs_you', { isUnread: true })],
    threads: [row('red', 'your_turn', { pullRequests: [pullRequest('open', 'failing')] }), row('old', 'your_turn', { group: 'older', pullRequests: [pullRequest('draft'), pullRequest('merged', 'failing')] })],
    merged: [row('done', 'merged', { pullRequests: [pullRequest('merged')] })],
    unthreadedPullRequests: { state: 'fresh', items: [{ repo: 'acme/app' }, { repo: 'acme/docs' }] },
};
const shown = (filters) => {
    const list = narrowList(data, { ...NO_FILTERS, ...filters });

    return [...list.needsYou, ...list.threads, ...list.merged].map((item) => item.id);
};

test('values of one filter add up, and two filters both have to fit', () => {
    assert.deepEqual(shown({ states: ['needs_you', 'merged'] }), ['ask', 'done']);
    assert.deepEqual(shown({ states: ['your_turn'], days: ['older'] }), ['old']);
    assert.deepEqual(shown({ isUnread: true }), ['ask']);
});

test('a row fits every kind of pull request it has, and only an open one can have failing checks', () => {
    assert.deepEqual(shown({ pullRequests: ['failing'] }), ['red']);
    assert.deepEqual(shown({ pullRequests: ['merged'] }), ['old', 'done']);
    assert.deepEqual(shown({ pullRequests: ['none'] }), ['ask']);
});

test('a pull request without a thread stays for its repository only', () => {
    const left = (filters) => narrowList(data, { ...NO_FILTERS, ...filters }).unthreadedPullRequests.items.length;

    assert.equal(left({}), 2);
    assert.equal(left({ repos: ['acme/app'] }), 1);
    assert.equal(left({ repos: ['acme/app'], days: ['today'] }), 0);
});

test('a count follows the other filters and not its own', () => {
    const { states, unread } = pageFacets(data, { ...NO_FILTERS, states: ['needs_you'], days: ['today'] });

    assert.equal(states.find((state) => state.key === 'your_turn').count, 1);
    assert.equal(unread, 1);
});

test('stored filters this release does not know are dropped', () => {
    assert.deepEqual(readFilters({ states: ['needs_you', 'asleep'], repos: ['acme/app', 4], days: 'today' }), { ...NO_FILTERS, states: ['needs_you'], repos: ['acme/app'] });
    assert.deepEqual(readFilters(null), NO_FILTERS);
});

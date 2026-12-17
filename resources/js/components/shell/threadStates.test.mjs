import assert from 'node:assert/strict';
import { test } from 'node:test';
import { arrivedRows, badgeCount, legacyGroups, listGroups, movesRows, sortByState, toggleCollapsed } from './threadStates.ts';

const row = (id, viewerState, extra = {}) => ({ id, viewerState, needsYouReason: null, status: 'stopped', group: 'today', lastActivityAt: '2026-12-16T10:00:00Z', ...extra });
const list = (extra = {}) => ({ starred: [], needsYou: [], threads: [], merged: [], ...extra });
const titles = (groups) => groups.map((group) => group.key);

test('state groups follow the priority order and leave empty ones out', () => {
    const data = list({
        needsYou: [row('a', 'needs_you')],
        threads: [row('b', 'waiting_on_others'), row('c', 'review_for_you'), row('d', 'working'), row('e', 'your_turn', { isDusty: true })],
        merged: [row('f', 'merged')],
        unthreadedPullRequests: { state: 'fresh', items: [{ repo: 'acme/app', number: 4, title: 'Bump', url: 'https://github.test/4', isDraft: false, updatedAt: null }] },
    });

    assert.deepEqual(titles(listGroups(data, 'state')), ['state:needs_you', 'state:review_for_you', 'state:working', 'state:waiting_on_others', 'state:merged', 'state:dust', 'state:pull_requests']);
    assert.deepEqual(listGroups(data, 'state').filter((group) => group.isLoud).map((group) => group.slug), ['needs-you', 'review-for-you']);
});

test('date groups keep the day groups, with the pull requests last', () => {
    const data = list({ threads: [row('a', 'working'), row('b', 'working', { group: 'older' })], unthreadedPullRequests: { state: 'fresh', items: [{ repo: 'r', number: 1, title: 't', url: 'u', isDraft: true, updatedAt: null }] } });

    assert.deepEqual(titles(listGroups(data, 'date')), ['date:today', 'date:older', 'date:pull_requests']);
});

test('a day group mixes every state, newest activity first', () => {
    const data = list({ needsYou: [row('asks', 'needs_you', { lastActivityAt: '2026-12-16T08:00:00Z' })], threads: [row('works', 'working', { lastActivityAt: '2026-12-16T09:00:00Z' })] });

    assert.deepEqual(listGroups(data, 'date')[0].rows.map((item) => item.id), ['works', 'asks']);
});

test('a starred row shows once, and starred rows sort by state, then newest activity', () => {
    const starred = [row('old', 'needs_you', { isStarred: true, lastActivityAt: '2026-12-01T00:00:00Z' }), row('quiet', 'working', { isStarred: true }), row('new', 'needs_you', { isStarred: true })];
    const groups = listGroups(list({ starred, needsYou: [starred[0]] }), 'state');

    assert.deepEqual(groups[0].rows.map((item) => item.id), ['new', 'old', 'quiet']);
    assert.equal(groups.length, 1);
    assert.deepEqual(sortByState([row('x', 'merged'), row('y', 'ready_to_merge')]).map((item) => item.id), ['y', 'x']);
});

test('a row from an older server without a state still lands in a group', () => {
    const groups = listGroups(list({ needsYou: [row('a', undefined, { needsYouReason: 'question' })], threads: [row('b', undefined, { status: 'running' })] }), 'state');

    assert.deepEqual(titles(groups), ['state:needs_you', 'state:working']);
});

test('toggling adds and removes the group key', () => {
    assert.deepEqual(toggleCollapsed(['state:merged'], 'date:older'), ['state:merged', 'date:older']);
    assert.deepEqual(toggleCollapsed(['state:merged', 'date:older'], 'state:merged'), ['date:older']);
});

test('a move is a row that changes group, not a row that comes or goes', () => {
    const before = list({ threads: [row('a', 'working'), row('b', 'working')] });

    assert.equal(movesRows(before, list({ threads: [row('a', 'review_for_you'), row('b', 'working')] }), 'state'), true);
    assert.equal(movesRows(before, list({ threads: [row('b', 'working'), row('c', 'needs_you')] }), 'state'), false);
    assert.equal(movesRows(before, list({ threads: [row('a', 'review_for_you'), row('b', 'working')] }), 'date'), false);
    assert.equal(movesRows(null, before, 'state'), false);
});

test('the badge counts attention when the server sends it, and needs you otherwise', () => {
    assert.equal(badgeCount({ needsYouCount: 1, attentionCount: 3 }), 3);
    assert.equal(badgeCount({ needsYouCount: 1 }, list({ attentionCount: 2 })), 2);
    assert.equal(badgeCount({ needsYouCount: 1 }), 1);
    assert.equal(badgeCount(null), undefined);
});

test('an older server keeps Needs you above the day groups', () => {
    const groups = legacyGroups(list({ needsYou: [row('a', undefined, { needsYouReason: 'question' })], threads: [row('b', undefined, { group: 'older' })] }));

    assert.deepEqual(groups.map((group) => group.slug), ['needs-you', 'older']);
});

test('a refresh names the rows it brought onto the list', () => {
    const before = list({ threads: [row('a', 'working')] });

    assert.deepEqual(arrivedRows(before, list({ needsYou: [row('b', 'needs_you')], threads: [row('a', 'working')] })), ['b']);
    assert.deepEqual(arrivedRows(before, list({ threads: [row('a', 'review_for_you')] })), []);
    assert.deepEqual(arrivedRows(before, list({ threads: [] })), []);
    assert.deepEqual(arrivedRows(null, before), []);
});

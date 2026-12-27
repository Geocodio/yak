import assert from 'node:assert/strict';
import { test } from 'node:test';
import { arrivedRows, badgeCount, isFolded, legacyGroups, listGroups, movesRows, readArrangement, sortByState, toggleCollapsed } from './threadStates.ts';

const row = (id, viewerState, extra = {}) => ({ id, viewerState, needsYouReason: null, status: 'stopped', group: 'today', lastActivityAt: '2026-12-16T10:00:00Z', ...extra });
const list = (extra = {}) => ({ starred: [], needsYou: [], threads: [], merged: [], ...extra });
const by = (grouping, extra = {}) => ({ grouping, subgroup: null, order: 'newest', details: [], ...extra });
const titles = (groups) => groups.map((group) => group.key);

test('state groups follow the priority order and leave empty ones out', () => {
    const data = list({
        needsYou: [row('a', 'needs_you')],
        threads: [row('b', 'waiting_on_others'), row('c', 'review_for_you'), row('d', 'working'), row('e', 'your_turn', { isDusty: true })],
        merged: [row('f', 'merged')],
        unthreadedPullRequests: { state: 'fresh', items: [{ repo: 'acme/app', number: 4, title: 'Bump', url: 'https://github.test/4', isDraft: false, updatedAt: null }] },
    });

    assert.deepEqual(titles(listGroups(data, by('state'))), ['state:needs_you', 'state:review_for_you', 'state:working', 'state:waiting_on_others', 'state:merged', 'state:dust', 'state:pull_requests']);
    assert.deepEqual(listGroups(data, by('state')).filter((group) => group.isLoud).map((group) => group.slug), ['needs-you', 'review-for-you']);
});

test('teleported threads have a quiet group of their own, right below Your turn', () => {
    const groups = listGroups(list({ threads: [row('a', 'working'), row('b', 'teleported'), row('c', 'your_turn')] }), by('state'));

    assert.deepEqual(groups.map((group) => group.title), ['Your turn', 'Teleported', 'Working']);
    assert.equal(groups[1].isLoud, false);
});

test('threads without an owner sit below what needs the person, quiet and claimable, in both groupings', () => {
    const data = list({ needsYou: [row('a', 'needs_you')], threads: [row('b', 'ready_to_merge')], needsOwner: [row('free', 'needs_you')] });
    const [, unowned] = listGroups(data, by('state'));

    assert.deepEqual(titles(listGroups(data, by('state'))), ['state:needs_you', 'state:needs_owner', 'state:ready_to_merge']);
    assert.deepEqual(titles(listGroups(data, by('date'))), ['date:needs_owner', 'date:today']);
    assert.equal(unowned.isLoud, false);
    assert.equal(unowned.isClaimable, true);
});

test('a claimed thread moves to another group instead of arriving as a new row', () => {
    const before = list({ needsOwner: [row('free', 'needs_you')] });
    const after = list({ needsYou: [row('free', 'needs_you')] });

    assert.equal(movesRows(before, after, by('state')), true);
    assert.deepEqual(arrivedRows(before, after), []);
});

test('date groups keep the day groups, with the pull requests last', () => {
    const data = list({ threads: [row('a', 'working'), row('b', 'working', { group: 'older' })], unthreadedPullRequests: { state: 'fresh', items: [{ repo: 'r', number: 1, title: 't', url: 'u', isDraft: true, updatedAt: null }] } });

    assert.deepEqual(titles(listGroups(data, by('date'))), ['date:today', 'date:older', 'date:pull_requests']);
});

test('a day group mixes every state, the newest thread first, and new activity moves nothing', () => {
    const asks = row('asks', 'needs_you', { startedAt: '2026-12-16T08:00:00Z' });
    const works = row('works', 'working', { startedAt: '2026-12-16T09:00:00Z', lastActivityAt: '2026-12-16T09:00:00Z' });
    const order = (data) => listGroups(data, by('date'))[0].rows.map((item) => item.id);

    assert.deepEqual(order(list({ needsYou: [asks], threads: [works] })), ['works', 'asks']);
    assert.deepEqual(order(list({ needsYou: [{ ...asks, lastActivityAt: '2026-12-16T11:00:00Z' }], threads: [works] })), ['works', 'asks']);
});

test('a row without a start time, such as a closed one, sorts by its last activity', () => {
    const data = list({ threads: [row('old', 'closed', { lastActivityAt: '2026-12-16T08:00:00Z' }), row('new', 'closed', { lastActivityAt: '2026-12-16T09:00:00Z' })] });

    assert.deepEqual(listGroups(data, by('date'))[0].rows.map((item) => item.id), ['new', 'old']);
});

test('a starred row shows once, and starred rows sort by state, then the newest thread', () => {
    const starred = [row('old', 'needs_you', { isStarred: true, startedAt: '2026-12-01T00:00:00Z', lastActivityAt: '2026-12-16T11:00:00Z' }), row('quiet', 'working', { isStarred: true }), row('new', 'needs_you', { isStarred: true, startedAt: '2026-12-15T00:00:00Z' })];
    const groups = listGroups(list({ starred, needsYou: [starred[0]] }), by('state'));

    assert.deepEqual(groups[0].rows.map((item) => item.id), ['new', 'old', 'quiet']);
    assert.equal(groups.length, 1);
    assert.deepEqual(sortByState([row('x', 'merged'), row('y', 'ready_to_merge')]).map((item) => item.id), ['y', 'x']);
});

test('a row from an older server without a state still lands in a group', () => {
    const groups = listGroups(list({ needsYou: [row('a', undefined, { needsYouReason: 'question' })], threads: [row('b', undefined, { status: 'running' })] }), by('state'));

    assert.deepEqual(titles(groups), ['state:needs_you', 'state:working']);
});

test('toggling adds and removes the group key', () => {
    assert.deepEqual(toggleCollapsed(['state:merged'], 'date:older'), ['state:merged', 'date:older']);
    assert.deepEqual(toggleCollapsed(['state:merged', 'date:older'], 'state:merged'), ['date:older']);
});

test('a move is a row that changes group, not a row that comes or goes', () => {
    const before = list({ threads: [row('a', 'working'), row('b', 'working')] });

    assert.equal(movesRows(before, list({ threads: [row('a', 'review_for_you'), row('b', 'working')] }), by('state')), true);
    assert.equal(movesRows(before, list({ threads: [row('b', 'working'), row('c', 'needs_you')] }), by('state')), false);
    assert.equal(movesRows(before, list({ threads: [row('a', 'review_for_you'), row('b', 'working')] }), by('date')), false);
    assert.equal(movesRows(null, before, by('state')), false);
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

test('a second level splits each group and leaves Starred whole', () => {
    const from = (id, repo, state, extra = {}) => row(id, state, { repo, title: id, source: { key: 'slack', label: 'Slack' }, starter: { key: 'yak', name: 'Yak' }, ...extra });
    const data = list({ starred: [from('star', 'acme/app', 'working')], needsYou: [from('ask', 'acme/docs', 'needs_you')], threads: [from('go', 'acme/docs', 'working'), from('none', 'workspace', 'working'), from('app', 'acme/app', 'your_turn')] });
    const groups = listGroups(data, by('repo', { subgroup: 'state' }));

    assert.deepEqual(groups.map((group) => group.title), ['Starred', 'acme/app', 'acme/docs', 'No repository']);
    assert.equal(groups[0].parts, undefined);
    assert.deepEqual(groups[2].parts.map((part) => [part.title, part.rows.map((item) => item.id)]), [['Needs you', ['ask']], ['Working', ['go']]]);
});

test('grouped by who started it, the person comes first and the others go by name', () => {
    const from = (id, key, name) => row(id, 'working', { starter: { key, name } });
    const data = list({ threads: [from('a', 'user:2', 'Zoe'), from('b', 'user:3', 'Amy'), from('c', 'user:1', 'Max')] });

    assert.deepEqual(listGroups(data, by('starter'), 'user:1').map((group) => group.title), ['You', 'Amy', 'Zoe']);
});

test('without groups there is one list, in the order the person picked', () => {
    const data = list({ threads: [row('a', 'working', { title: 'Beta' }), row('b', 'working', { title: 'Alpha' })] });
    const [group] = listGroups(data, by('none', { order: 'title' }));

    assert.deepEqual([group.title, ...group.rows.map((item) => item.id)], ['Threads', 'b', 'a']);
});

test('a stored arrangement keeps what is known and never groups twice by the same thing', () => {
    assert.deepEqual(readArrangement({ grouping: 'repo', subgroup: 'repo', order: 'size', details: ['time', 'mood'] }), { grouping: 'repo', subgroup: null, order: 'newest', details: ['time'] });
    assert.deepEqual(readArrangement({ grouping: 'none', subgroup: 'state', details: [] }), { grouping: 'none', subgroup: null, order: 'newest', details: [] });
});

test('a thread without a repository, or one that still waits for it, is under No repository', () => {
    const data = list({ threads: [row('a', 'working', { repo: 'workspace' }), row('b', 'needs_you', { repo: 'unknown' }), row('c', 'working', { repo: 'acme/app' })] });

    assert.deepEqual(listGroups(data, by('repo')).map((group) => [group.title, group.rows.length]), [['acme/app', 1], ['No repository', 2]]);
});

test('snoozed threads come last in every grouping, folded until the person opens the group', () => {
    const data = list({ threads: [row('a', 'your_turn')], merged: [row('b', 'merged')], snoozed: [row('soon', 'needs_you'), row('late', 'working')] });

    for (const grouping of ['state', 'date', 'none']) {
        const last = listGroups(data, by(grouping)).at(-1);

        assert.equal(last.key, 'open:snoozed');
        assert.equal(last.isLoud, false);
        assert.deepEqual(last.rows.map(({ id }) => id), ['soon', 'late']);
        assert.equal(isFolded(last, ['state:merged']), true);
        assert.equal(isFolded(last, toggleCollapsed([], last.key)), false);
    }
    assert.deepEqual(titles(listGroups(list({ threads: [row('a', 'your_turn')] }), by('state'))), ['state:your_turn']);
});

test('a snoozed thread moves to its group instead of leaving, and comes back without arriving', () => {
    const awake = list({ threads: [row('a', 'your_turn')] });
    const asleep = list({ snoozed: [row('a', 'your_turn')] });

    assert.equal(movesRows(awake, asleep, by('state')), true);
    assert.deepEqual(arrivedRows(asleep, awake), []);
});

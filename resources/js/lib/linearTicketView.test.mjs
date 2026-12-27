import assert from 'node:assert/strict';
import { test } from 'node:test';
import { DEFAULT_VIEW, NO_FILTERS, filterNames, filterOptions, isFolded, narrowTickets, nested, readTicketView, shownTickets, threadCount, ticketGroups } from './linearTicketView.ts';

const teams = [{ key: 'ENG', name: 'Engineering' }, { key: 'WEB', name: 'Website' }];
const states = { todo: ['Todo', 'unstarted', 1], backlog: ['Backlog', 'backlog', 0], progress: ['In Progress', 'started', 2], review: ['In Review', 'started', 3], done: ['Done', 'completed', 4] };
const ticket = (identifier, state = 'todo', change = {}) => ({ id: identifier, identifier, title: identifier, priority: 0, teamKey: 'ENG', stateName: states[state][0], stateType: states[state][1], statePosition: states[state][2], createdAt: '', updatedAt: '', parentIdentifier: null, labels: [], pullRequests: [], cycleSpan: null, projectName: null, thread: null, ...change });
const thread = { id: 't', state: 'working', stateLine: null, ownerName: null };
const cycle = (label, startsAt) => ({ label, startsAt, endsAt: startsAt });
const names = (tickets) => tickets.map((entry) => entry.identifier);
const outline = (groups) => groups.map((group) => [group.title, names(group.tickets)]);
const group = (tickets, change = {}, isMine = true) => ticketGroups(tickets, { ...DEFAULT_VIEW, subgroup: null, ...change }, teams, isMine);

test('threads and tickets to start come first, then the states of the team, folded', () => {
    const tickets = [ticket('DONE', 'done', { thread }), ticket('REVIEW', 'review'), ticket('BACKLOG', 'backlog'), ticket('PROGRESS', 'progress'), ticket('LOW', 'todo', { priority: 4 }), ticket('NONE'), ticket('URGENT', 'todo', { priority: 1 }), ticket('MINE', 'progress', { thread })];
    const groups = group(tickets);

    assert.deepEqual(outline(groups), [['Your threads', ['MINE']], ['Todo', ['URGENT', 'LOW', 'NONE']], ['Backlog', ['BACKLOG']], ['In Progress', ['PROGRESS']], ['In Review', ['REVIEW']], ['Done', ['DONE']]]);
    assert.deepEqual(groups.map((entry) => isFolded(entry, [])), [false, false, false, true, true, true]);
    assert.deepEqual(names(shownTickets(groups, ['status:In Review', 'status:Todo'])), ['MINE', 'BACKLOG', 'REVIEW']);
    assert.deepEqual(outline(group(tickets, {}, false)).map(([title]) => title).slice(0, 3), ['Todo', 'Backlog', 'Somebody has a thread']);
});

test('groups by any field, with the tickets that have none last', () => {
    const tickets = [ticket('A', 'todo', { labels: [{ name: 'Bug' }, { name: 'API' }], priority: 2 }), ticket('B', 'todo', { projectName: 'Billing', teamKey: 'WEB', cycleSpan: cycle('Cycle 10', '2026-03-05T12:00:00Z') }), ticket('C', 'progress', { cycleSpan: cycle('Cycle 9', '2026-02-19T12:00:00Z') })];

    assert.deepEqual(outline(group(tickets, { group: 'label' })), [['API', ['A']], ['Bug', ['A']], ['No label', ['B', 'C']]]);
    assert.deepEqual(outline(group(tickets, { group: 'project' })), [['Billing', ['B']], ['No project', ['A', 'C']]]);
    assert.deepEqual(outline(group(tickets, { group: 'team' })), [['Engineering', ['A', 'C']], ['Website', ['B']]]);
    assert.deepEqual(outline(group(tickets, { group: 'priority' })), [['High', ['A']], ['No priority', ['B', 'C']]]);
    assert.deepEqual(group(tickets, { group: 'cycle' }).map(({ title, note }) => [title, note]), [['Cycle 9', 'Feb 19 to Feb 19'], ['Cycle 10', 'Mar 5 to Mar 5'], ['No cycle', null]]);
    assert.deepEqual(outline(group(tickets, { group: null })), [['All tickets', ['A', 'B', 'C']]]);
    assert.ok(group(tickets, { group: 'project' }).every((entry) => !isFolded(entry, [])));
});

test('the second level shows a cycle only when there is more than one', () => {
    const inCycle = (identifier, label) => ticket(identifier, 'todo', { cycleSpan: cycle(label, '2026-03-05T12:00:00Z') });
    const parts = (tickets, subgroup) => group(tickets, { subgroup })[0].parts?.map((part) => part.title) ?? null;

    assert.equal(parts([inCycle('A', 'Nine'), inCycle('B', 'Nine')], 'cycle'), null);
    assert.deepEqual(parts([inCycle('A', 'Nine'), inCycle('B', 'Eight')], 'cycle'), ['Eight', 'Nine']);
    assert.deepEqual(parts([ticket('A')], 'team'), ['Engineering']);
});

test('sorts by the picked order', () => {
    const tickets = [ticket('B', 'todo', { createdAt: '2026-01-02', updatedAt: '2026-01-03' }), ticket('A', 'todo', { createdAt: '2026-01-01', updatedAt: '2026-01-04', priority: 4 })];
    const sorted = (order) => names(group(tickets, { order })[0].tickets);

    assert.deepEqual(['priority', 'newest', 'updated', 'title'].map(sorted), [['A', 'B'], ['B', 'A'], ['A', 'B'], ['A', 'B']]);
});

test('puts a sub-issue under its parent when both are there', () => {
    const tickets = [ticket('CHILD', 'todo', { parentIdentifier: 'PARENT' }), ticket('ORPHAN', 'todo', { parentIdentifier: 'ELSEWHERE' }), ticket('PARENT')];

    assert.deepEqual(nested(tickets).map(({ ticket: entry, isChild }) => [entry.identifier, isChild]), [['ORPHAN', false], ['PARENT', false], ['CHILD', true]]);
});

test('filters by several values of one field and by every field at once', () => {
    const tickets = [ticket('A', 'todo', { labels: [{ name: 'Bug' }], thread }), ticket('B', 'progress', { labels: [{ name: 'Bug' }], pullRequests: [{ state: 'merged' }, { state: null }] }), ticket('C')];
    const fit = (change) => names(narrowTickets(tickets, { ...NO_FILTERS, ...change }));

    assert.deepEqual(fit({}), ['A', 'B', 'C']);
    assert.deepEqual(fit({ statuses: ['Todo', 'In Progress'], labels: ['Bug'] }), ['A', 'B']);
    assert.deepEqual(fit({ labels: ['__none__'] }), ['C']);
    assert.deepEqual(fit({ pullRequests: ['merged'] }), ['B']);
    assert.deepEqual(fit({ hasThread: true }), ['A']);
    assert.equal(threadCount(tickets, { ...NO_FILTERS, statuses: ['In Progress'] }), 0);
});

test('counts what each value would show given the other filters', () => {
    const tickets = [ticket('A', 'todo', { priority: 1, labels: [{ name: 'Bug' }] }), ticket('B'), ticket('C', 'progress', { priority: 4 })];
    const filters = { ...NO_FILTERS, statuses: ['Todo'], priorities: ['1'] };

    assert.deepEqual(filterOptions(tickets, filters, 'priorities', teams), [{ key: '1', label: 'Urgent', count: 1 }, { key: '4', label: 'Low', count: 0 }, { key: '0', label: 'No priority', count: 1 }]);
    assert.deepEqual(filterOptions(tickets, filters, 'labels', teams).map(({ label, count }) => [label, count]), [['Bug', 1], ['No label', 0]]);
    assert.deepEqual(filterNames({ ...filters, teams: ['WEB'], labels: ['__none__'], pullRequests: ['open'], hasThread: true }, teams), ['Todo', 'Urgent', 'No label', 'Website', 'Open PR', 'Has a thread']);
});

test('reads a stored view, and leaves out what this release does not know', () => {
    assert.deepEqual(readTicketView({}), DEFAULT_VIEW);
    assert.deepEqual(readTicketView({ group: 'mood', subgroup: null, order: 'mood', details: ['mood', 'points'], collapsed: 'x', filters: { labels: ['Bug', 7], mood: ['good'], hasThread: 1 } }), { ...DEFAULT_VIEW, subgroup: null, details: ['points'], filters: { ...NO_FILTERS, labels: ['Bug'] } });
    assert.equal(readTicketView({ group: null, subgroup: 'team' }).subgroup, null);
    assert.equal(readTicketView({ group: 'cycle' }).subgroup, null);
});

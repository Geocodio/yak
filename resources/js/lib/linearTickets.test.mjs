import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cycleLine, freeGroups, ownGroups, scopeChoices, scopeOf, startEffect, ticketsIn } from './linearTickets.ts';

const team = (change = {}) => ({ key: 'ENG', name: 'Engineering', hasCycles: true, active: { label: 'Cycle 7', endsAt: '2026-03-04T12:00:00Z' }, next: { label: 'Cycle 8', startsAt: '2026-03-20T12:00:00Z' }, ...change });
const ticket = (identifier, change = {}) => ({ id: identifier, identifier, title: identifier, url: '', priority: 0, estimate: null, teamKey: 'ENG', stateName: 'Todo', stateType: 'unstarted', projectName: null, cycle: 'active', isMine: true, thread: null, ...change });
const thread = (state) => ({ id: 't', state, stateLine: null, ownerName: null });
const now = Date.parse('2026-03-02T09:30:00Z');
const names = (groups) => groups.map((group) => [group.key, group.tickets.map((entry) => entry.identifier)]);

test('groups own tickets by what they wait for, urgent work first', () => {
    const { groups, done } = ownGroups([
        ticket('LOW', { priority: 4 }), ticket('NONE'), ticket('URGENT', { priority: 1 }), ticket('STARTED', { stateType: 'started' }),
        ticket('WORKING', { thread: thread('working') }), ticket('ASKS', { thread: thread('needs_you') }), ticket('DONE', { stateType: 'completed' }), ticket('FREE', { isMine: false }),
    ]);

    assert.deepEqual(names(groups), [['waiting', ['ASKS']], ['going', ['STARTED', 'WORKING']], ['todo', ['URGENT', 'LOW', 'NONE']]]);
    assert.deepEqual(done.map((entry) => entry.identifier), ['DONE']);
});

test('puts free tickets that somebody has a thread for last', () => {
    assert.deepEqual(names(freeGroups([ticket('HELD', { isMine: false, thread: thread('working') }), ticket('FREE', { isMine: false }), ticket('MINE')])), [['loose', ['FREE']], ['held', ['HELD']]]);
});

test('falls back when there is no cycle now, or none at all', () => {
    assert.equal(scopeOf('cycle', [team()]), 'cycle');
    assert.equal(scopeOf('cycle', [team({ active: null })]), 'next');
    assert.equal(scopeOf('next', [team()]), 'next');
    assert.equal(scopeOf('next', [team({ next: null })]), 'cycle');
    assert.equal(scopeOf('next', [team({ active: null, next: null, hasCycles: false })]), 'open');
    assert.deepEqual(scopeChoices([team({ next: null })]), ['cycle', 'open']);
    assert.deepEqual(scopeChoices([team({ active: null, next: null })]), []);
});

test('a scope keeps finished tickets of the cycle, and leaves them out of all open', () => {
    const list = { teams: [team(), team({ key: 'WEB', active: { label: 'Cycle 3', endsAt: '' } })], tickets: [ticket('A', { stateType: 'completed' }), ticket('B', { cycle: 'next' }), ticket('C', { cycle: null, teamKey: 'WEB' })] };
    const inScope = (scope, teamKey = null) => ticketsIn(list, scope, teamKey).map((entry) => entry.identifier);

    assert.deepEqual([inScope('cycle'), inScope('next'), inScope('open'), inScope('open', 'WEB')], [['A'], ['B'], ['B', 'C'], ['C']]);
});

test('this cycle has the open tickets of a team without cycles too', () => {
    const list = { teams: [team(), team({ key: 'WEB', hasCycles: false, active: null, next: null })], tickets: [ticket('A'), ticket('B', { cycle: null }), ticket('C', { cycle: null, teamKey: 'WEB' })] };

    assert.deepEqual(['cycle', 'next'].map((scope) => ticketsIn(list, scope, null).map((entry) => entry.identifier)), [['A', 'C'], []]);
});

test('names the cycle and its date only when the teams share them', () => {
    assert.deepEqual(cycleLine('cycle', [team()], now), { label: 'Cycle 7', date: 'ends Wednesday' });
    assert.deepEqual(cycleLine('next', [team()], now), { label: 'Cycle 8', date: 'starts Mar 20' });
    assert.deepEqual(cycleLine('cycle', [team(), team({ active: { label: 'Cycle 3', endsAt: '2026-03-20T12:00:00Z' } })], now), { label: 'This cycle', date: null });
    assert.deepEqual(cycleLine('open', [team({ hasCycles: false })], now), { label: 'All open tickets', date: 'No cycles in your teams' });
});

test('says what a start does to the ticket', () => {
    assert.equal(startEffect(ticket('ENG-1', { isMine: false }), true), 'Starting assigns ENG-1 to you and moves it to in progress.');
    assert.equal(startEffect(ticket('ENG-1', { isMine: false }), false), 'Starting assigns ENG-1 to you.');
    assert.equal(startEffect(ticket('ENG-1'), true), 'Starting moves ENG-1 to in progress.');
    assert.equal(startEffect(ticket('ENG-1', { stateType: 'started' }), true), 'ENG-1 links to the new thread.');
});

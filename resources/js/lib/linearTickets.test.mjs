import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cycleLine, cycleNames, isCutOff, isReadyToStart, scopeChoices, scopeOf, startEffect, ticketsIn, underWayLine } from './linearTickets.ts';

const team = (change = {}) => ({ key: 'ENG', name: 'Engineering', hasCycles: true, active: { label: 'Cycle 7', endsAt: '2026-03-04T12:00:00Z' }, next: { label: 'Cycle 8', startsAt: '2026-03-20T12:00:00Z' }, ...change });
const ticket = (identifier, change = {}) => ({ id: identifier, identifier, title: identifier, url: '', priority: 0, estimate: null, teamKey: 'ENG', stateName: 'Todo', stateType: 'unstarted', projectName: null, pullRequests: [], cycle: 'active', isMine: true, thread: null, ...change });
const now = Date.parse('2026-03-02T09:30:00Z');

test('offers a start only for work that nobody does yet, and says why not for the rest', () => {
    const pull = (number) => ({ number, title: '', url: '', state: 'open' });
    const line = (change) => underWayLine(ticket('ENG-1', change));
    const thread = (ownerName) => ({ id: 't', state: 'working', stateLine: null, ownerName });

    assert.deepEqual([{}, { stateType: 'backlog' }, { stateType: 'started' }, { stateType: 'completed' }, { thread: thread(null) }].map((change) => isReadyToStart(ticket('A', change))), [true, true, false, false, false]);
    assert.equal(line({}), null);
    assert.equal(line({ thread: thread(null), stateType: 'started' }), null);
    assert.equal(line({ thread: thread('Priya Shah') }), 'Priya Shah already has a thread for this ticket.');
    assert.equal(line({ stateType: 'started', stateName: 'In Review', pullRequests: [pull(415)] }), 'Linear has this ticket in “In Review”, with pull request #415.');
    assert.equal(line({ stateType: 'started', stateName: 'Live', pullRequests: [pull(1), pull(2)] }), 'Linear has this ticket in “Live”, with 2 pull requests.');
    assert.equal(line({ stateType: 'started', stateName: 'In Progress' }), 'Linear has this ticket in “In Progress”. It knows no pull request for it yet.');
    assert.equal(line({ stateType: 'completed', stateName: 'Done' }), 'Linear has this ticket in “Done”.');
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

test('says that tickets are missing only where they are', () => {
    const cut = (cutOff, scope, isOwnTab, teams = [team()]) => isCutOff({ cutOff, teams }, scope, isOwnTab);

    assert.deepEqual([cut(['rest'], 'cycle', true), cut(['rest'], 'cycle', false), cut(['rest'], 'next', false), cut(['rest'], 'open', true), cut(['rest'], 'open', false)], [false, false, false, false, true]);
    assert.equal(cut(['rest'], 'cycle', false, [team(), team({ key: 'OPS', active: null, next: null })]), true);
    assert.deepEqual([cut(['mine'], 'cycle', true), cut(['mine'], 'cycle', false), cut(['free'], 'cycle', false), cut(['free'], 'cycle', true)], [true, false, true, false]);
    assert.deepEqual([cut(['done'], 'cycle', true), cut(['done'], 'open', true)], [true, false]);
});

test('names the cycle and its date only when the teams share them', () => {
    assert.deepEqual(cycleLine('cycle', [team()], now), { label: 'Cycle 7', date: 'ends Wednesday' });
    assert.deepEqual(cycleLine('next', [team()], now), { label: 'Cycle 8', date: 'starts Mar 20' });
    assert.deepEqual(cycleLine('cycle', [team(), team({ active: { label: 'Cycle 3', endsAt: '2026-03-20T12:00:00Z' } })], now), { label: 'This cycle', date: null });
    assert.deepEqual(cycleLine('open', [team({ hasCycles: false })], now), { label: 'All open tickets', date: 'No cycles in your teams' });
});

test('a choice of a cycle names it, and every one when the teams differ', () => {
    const other = team({ active: { label: 'Cycle 3', endsAt: '2026-03-20T12:00:00Z' }, next: null });

    assert.deepEqual(['cycle', 'next', 'open'].map((scope) => cycleNames(scope, [team(), team(), other])), ['Cycle 7, Cycle 3', 'Cycle 8', undefined]);
});

test('says what a start does to the ticket', () => {
    assert.equal(startEffect(ticket('ENG-1', { isMine: false }), true), 'Starting assigns ENG-1 to you and moves it to in progress.');
    assert.equal(startEffect(ticket('ENG-1', { isMine: false }), false), 'Starting assigns ENG-1 to you.');
    assert.equal(startEffect(ticket('ENG-1'), true), 'Starting moves ENG-1 to in progress.');
    assert.equal(startEffect(ticket('ENG-1', { stateType: 'started' }), true), 'ENG-1 links to the new thread.');
});

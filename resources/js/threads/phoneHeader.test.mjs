import assert from 'node:assert/strict';
import { test } from 'node:test';
import { failedStepReason, isProgressShownOnPhone, isStepNearFocus, headerPill, progressFocusIndex, withStoppedStep } from './phoneHeader.ts';

const base = { noticeStatus: null, isClosed: false, isLegacy: false, isHeldForCoOwner: false, isWorking: false, pullRequest: null, isStopped: false, failedStepLabel: null };

test('the pill names the pull request state', () => {
    assert.deepEqual(headerPill({ ...base, pullRequest: { number: 1205, state: 'open' } }), { label: '#1205 Open', tone: 'ok' });
    assert.equal(headerPill({ ...base, pullRequest: { number: 1205, state: 'merged' } })?.label, '#1205 Merged');
    assert.equal(headerPill({ ...base, pullRequest: { number: 1205, state: 'closed' } })?.label, '#1205 Closed');
});

test('a notice, closed and held outrank the pull request; stopped carries its reason', () => {
    const pullRequest = { number: 1, state: 'open' };
    assert.equal(headerPill({ ...base, pullRequest, noticeStatus: { label: 'Usage limit', tone: 'fail' } })?.label, 'Usage limit');
    assert.equal(headerPill({ ...base, pullRequest, isClosed: true })?.label, 'Closed');
    assert.equal(headerPill({ ...base, isLegacy: true })?.label, 'Closed');
    assert.equal(headerPill({ ...base, isHeldForCoOwner: true })?.label, 'PR held for a co-owner');
    assert.equal(headerPill({ ...base, pullRequest, isWorking: true })?.label, 'Working');
    assert.equal(headerPill({ ...base, isStopped: true, failedStepLabel: 'CI failed' })?.label, 'Stopped, CI failed');
    assert.equal(headerPill({ ...base, isStopped: true })?.label, 'Stopped');
    assert.equal(headerPill(base), null);
});

test('the failed step loses its attempt count', () => {
    assert.equal(failedStepReason('CI failed, 2 of 2'), 'CI failed');
    assert.equal(failedStepReason('CI failed 1 of 2'), 'CI failed');
    assert.equal(failedStepReason('CI failed'), 'CI failed');
    assert.equal(failedStepReason(null), null);
});

test('the phone progress row shows while working or stopped only', () => {
    assert.deepEqual(['working', 'stopped', 'done', 'closed', 'needs_you', 'waiting_for_co_owner'].map(isProgressShownOnPhone), [true, true, false, false, false, false]);
});

test('the window shows two steps before the focus and one after', () => {
    const visible = (states) => {
        const focus = progressFocusIndex(states);
        return states.map((_, index) => isStepNearFocus(index, focus));
    };
    const seven = (focusState, at) => Array.from({ length: 7 }, (_, index) => (index < at ? 'done' : index === at ? focusState : 'upcoming'));

    assert.deepEqual(visible(seven('current', 0)), [true, true, false, false, false, false, false]);
    assert.deepEqual(visible(seven('current', 3)), [false, true, true, true, true, false, false]);
    assert.deepEqual(visible(seven('current', 6)), [false, false, false, false, true, true, true]);
    assert.deepEqual(visible(seven('failed', 3)), [false, true, true, true, true, false, false]);
});

test('a thread waiting for a repository shows the No repository yet pill', () => {
    assert.deepEqual(headerPill({ ...base, isWaitingForRepository: true }), { label: 'No repository yet', tone: 'warn' });
    assert.equal(isProgressShownOnPhone('needs_you'), false);
});

test('a main thread speaks for its sub-threads: a question first, then a failure, then the work', () => {
    const rowsIn = (...states) => states.map((state) => ({ name: 'Website', state, stateText: '' }));
    const rows = (...states) => headerPill({ ...base, rows: rowsIn(...states) });
    assert.deepEqual(headerPill({ ...base, questionCount: 1, isWorking: true, rows: rowsIn('failed', 'working') }), { label: '1 question', tone: 'accent' });
    assert.equal(headerPill({ ...base, questionCount: 2 })?.label, '2 questions');
    assert.equal(headerPill({ ...base, isWaitingForStart: true, rows: rowsIn('planned', 'planned') })?.label, 'Plan ready');
    assert.deepEqual(rows('failed', 'working', 'ready'), { label: '1 failed', tone: 'fail' });
    // While the main thread works it may still start the failed part again by itself.
    assert.equal(headerPill({ ...base, isWorking: true, rows: rowsIn('failed') })?.label, 'Working');
    assert.equal(rows('working', 'ready')?.label, 'Working');
    assert.equal(rows('checks', 'ready')?.label, 'Checks running');
    // What waits for another person, or for a free place, is not work and not ready.
    assert.deepEqual(rows('waiting', 'ready'), { label: 'Waiting', tone: 'neutral' });
    assert.equal(rows('checks', 'waiting')?.label, 'Checks running');
    assert.deepEqual(rows('ready', 'merged'), { label: 'Ready for review', tone: 'ok' });
    assert.deepEqual(rows('merged', 'merged'), { label: 'Merged', tone: 'merged' });
    assert.equal(rows('done', 'done'), null);
});

test('what the thread or a sub-thread needs from the viewer stands in the header', () => {
    const needs = (name, stateText) => ({ name, state: 'needs_you', stateText });

    assert.deepEqual(headerPill({ ...base, isWorking: true, ownRequest: 'Sign in to Tracker' }), { label: 'Sign in to Tracker', tone: 'accent' });
    assert.equal(headerPill({ ...base, questionCount: 1, ownRequest: 'Pick a page' })?.label, '1 question');
    assert.deepEqual(headerPill({ ...base, rows: [needs('Website', 'Pick a page'), { name: 'App', state: 'ready', stateText: 'Ready to merge' }] }), { label: 'Website: Pick a page', tone: 'accent' });
    assert.equal(headerPill({ ...base, rows: [needs('Website', 'Asks you')] })?.label, 'Website asks you');
    assert.equal(headerPill({ ...base, rows: [needs('Website', 'Asks you'), needs('App', 'Pick a page')] })?.label, '2 need you');
});

test('a question for somebody else waits for that person, after what runs or failed', () => {
    const asked = { ...base, asksPerson: 'Jane' };
    assert.deepEqual(headerPill(asked), { label: 'Asks Jane', tone: 'neutral' });
    assert.deepEqual(headerPill({ ...asked, rows: [{ name: 'Website', state: 'waiting', stateText: 'Asks Jane' }, { name: 'App', state: 'ready', stateText: 'Ready to merge' }] }), { label: 'Asks Jane', tone: 'neutral' });
    assert.equal(headerPill({ ...asked, isWorking: true }).label, 'Working');
    assert.equal(headerPill({ ...asked, questionCount: 1 }).label, '1 question');
});

test('a closed thread whose pull requests are all merged says so', () => {
    const merged = { state: 'merged' };
    assert.deepEqual(headerPill({ ...base, isClosed: true, familyPullRequests: [merged, merged] }), { label: 'Merged', tone: 'merged' });
    assert.equal(headerPill({ ...base, isClosed: true, familyPullRequests: [merged, { state: 'closed' }] })?.label, 'Closed');
});

test('work that stopped reads as failed at the step it was in', () => {
    const progress = { steps: [{ key: 'picked_up', state: 'done' }, { key: 'working', state: 'current' }, { key: 'pushed', state: 'upcoming' }] };

    assert.deepEqual(withStoppedStep(progress, 'stopped').steps.map((step) => step.state), ['done', 'failed', 'upcoming']);
    assert.equal(withStoppedStep(progress, 'working'), progress);
    assert.equal(withStoppedStep(null, 'stopped'), null);
    assert.equal(withStoppedStep({ steps: [{ key: 'working', state: 'done' }, { key: 'pull_request', state: 'current' }] }, 'stopped'), null);
});

test('a failed request says Failed, like the sidebar, and work that was cancelled or held says Stopped', () => {
    assert.deepEqual(headerPill({ ...base, isStopped: true, hasFailed: true }), { label: 'Failed', tone: 'fail' });
    assert.deepEqual(headerPill({ ...base, isStopped: true, hasFailed: true, failedStepLabel: 'CI failed, 2 of 2' })?.tone, 'fail');
    assert.equal(headerPill({ ...base, isStopped: true, hasFailed: true, failedStepLabel: 'CI failed' })?.label, 'CI failed');
    assert.equal(headerPill({ ...base, isStopped: true })?.label, 'Stopped');
});

test('a stop outranks an open pull request', () => {
    assert.equal(headerPill({ ...base, isStopped: true, pullRequest: { number: 41, state: 'open' } })?.label, 'Stopped');
});

test('a public sub-thread whose brief waits for a person says so before anything else about its work', () => {
    assert.deepEqual(headerPill({ ...base, isWaitingForReview: true, isWorking: true }), { label: 'Needs review', tone: 'accent' });
});

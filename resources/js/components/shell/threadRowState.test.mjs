import assert from 'node:assert/strict';
import test from 'node:test';
import { buildSummary, familyRests, familyState, stateDetail, subThreadSummary } from './threadRowState.ts';

const pullRequest = (state = 'open', ciStatus = 'passing') => ({ number: 7, url: '#', state, ciStatus, repo: 'acme/app', additions: 1, deletions: 1, changedFiles: 1 });
const children = (...states) => states.map((state) => ({ state }));
const sentence = (fields) => familyState({ status: 'stopped', children: [], pullRequests: [], ...fields })?.text ?? null;
const tone = (fields) => familyState({ status: 'stopped', children: [], pullRequests: [], ...fields })?.tone ?? null;

test('the main row says what its family does now', () => {
    assert.equal(sentence({ children: children('working', 'done') }), '1 sub-thread working');
    assert.equal(sentence({ children: children('starting', 'starting') }), 'Starting 2 sub-threads');
    assert.equal(sentence({ children: children('checks', 'waiting') }), 'CI runs on 1 sub-thread');
    assert.equal(sentence({ children: children('waiting', 'done') }), '1 sub-thread waiting');
    assert.equal(sentence({ children: children('done') }), '1 sub-thread done');
    assert.equal(sentence({ pullRequests: [pullRequest('merged'), pullRequest('merged')] }), 'All merged');
    assert.equal(sentence({ pullRequests: [pullRequest('merged'), pullRequest('closed')] }), 'Pull requests closed');
    assert.equal(sentence({ pullRequests: [pullRequest()] }), null);
});

test('a sub-thread whose CI passed does not read as checks that run while Yak works on its review', () => {
    const fixing = { state: 'checks', stateText: 'Fixing feedback' };
    const reviewed = { state: 'checks', stateText: 'Yak is checking' };
    const checking = { state: 'checks', stateText: 'Checks are running' };

    assert.equal(sentence({ children: [fixing, reviewed, { state: 'ready' }] }), 'Fixing feedback on 1 sub-thread');
    assert.equal(sentence({ children: [reviewed, reviewed] }), 'Yak is checking 2 sub-threads');
    assert.equal(sentence({ children: [fixing, checking] }), 'CI runs on 1 sub-thread');
});

test('findings that Yak left open ask for a person, before the work of other sub-threads', () => {
    const left = { state: 'waiting', stateText: 'Yak found problems' };

    assert.deepEqual(familyState({ status: 'stopped', children: [left, { state: 'working' }], pullRequests: [] }), { text: 'Findings open on 1 sub-thread', tone: 'accent' });
    assert.equal(sentence({ status: 'running', children: [left, { state: 'working' }] }), '1 sub-thread working');
});

test('a failure comes before what is ready, and only a pull request whose CI passed is to review', () => {
    const pullRequests = [pullRequest(), pullRequest('open', 'failing'), pullRequest('open', 'pending'), pullRequest('merged')];

    assert.deepEqual(familyState({ status: 'stopped', children: children('ready', 'failed', 'checks', 'merged'), pullRequests }), { text: '1 sub-thread failed', tone: 'fail' });
    // A main thread that works may still start the failed part again by itself.
    assert.equal(sentence({ status: 'running', children: children('failed', 'working') }), '1 sub-thread working');
    assert.equal(sentence({ children: children('ready', 'checks', 'merged'), pullRequests: [pullRequest(), pullRequest('open', 'pending'), pullRequest('merged')] }), 'CI runs on 1 pull request');
    assert.equal(sentence({ pullRequests: [pullRequest(), pullRequest('draft')] }), '2 pull requests to review');
    assert.equal(sentence({ pullRequests: [pullRequest('merged'), pullRequest('draft')] }), '1 pull request to review');
    assert.equal(tone({ pullRequests: [pullRequest('open', 'failing'), pullRequest('merged')] }), 'fail');
    assert.deepEqual(familyState({ status: 'stopped', children: [], pullRequests: [pullRequest('open', 'no_answer'), pullRequest('merged')] }), { text: 'No answer from CI', tone: 'fail' });
    assert.equal(sentence({ pullRequests: [pullRequest('open', 'no_answer'), pullRequest()] }), '1 pull request to review');
    assert.equal(tone({ pullRequests: [pullRequest(), pullRequest()] }), 'ok');
});

test('the tooltip says more than the name of the state, or nothing', () => {
    const row = { status: 'stopped', needsYouReason: null, needsYouLabel: null, stateLine: null, isFailed: false, isPausedForUpdate: false, children: [], pullRequests: [], viewerState: 'your_turn' };

    assert.equal(stateDetail(row), null);
    assert.equal(stateDetail({ ...row, viewerState: 'review_for_you', stateLine: 'CI passed · your review' }), 'CI passed · your review');
    assert.equal(stateDetail({ ...row, viewerState: 'merged', stateLine: 'Merged' }), null);
    assert.equal(stateDetail({ ...row, isFailed: true }), 'Failed');
    assert.equal(stateDetail({ ...row, isFailed: true, viewerState: 'needs_you', stateLine: 'Failed' }), 'Failed');
    // A teammate's thread waits on them, and still says that it failed.
    assert.equal(stateDetail({ ...row, isFailed: true, viewerState: 'waiting_on_others', stateLine: 'Waiting on Priya Shah' }), 'Failed · Waiting on Priya Shah');
    assert.equal(stateDetail({ ...row, status: 'running', viewerState: 'working', isPausedForUpdate: true }), 'Paused for update');
    assert.equal(stateDetail({ ...row, status: 'running', viewerState: 'working', children: children('working') }), '1 sub-thread working');
    // The row cuts a long step, so the tooltip has all of it.
    assert.equal(stateDetail({ ...row, status: 'running', viewerState: 'working', step: 'Write the export: CSV first, then JSON', children: children('working') }), 'Write the export: CSV first, then JSON');
});

test('the tooltip counts the sub-threads by state', () => {
    assert.equal(subThreadSummary([]), null);
    assert.equal(subThreadSummary(children('done', 'done')), '2 done');
    assert.equal(subThreadSummary(children('done', 'working', 'done', undefined)), '4: 2 done, 1 working, 1 waiting');
    assert.equal(subThreadSummary([{ state: 'checks', stateText: 'Fixing feedback' }, { state: 'checks', stateText: 'Checks are running' }, { state: 'waiting', stateText: 'Yak found problems' }, { state: 'checks', stateText: 'Yak is checking' }]), '4: 1 fixing feedback, 1 CI running, 1 findings open, 1 checking');
    // Whom a sub-thread asks is not a state of its own.
    assert.equal(subThreadSummary([{ state: 'waiting', stateText: 'Asks Jane' }, { state: 'waiting', stateText: 'Waits for a free place' }]), '2 waiting');
});

test('the tooltip counts the builds of an idea by state', () => {
    assert.equal(buildSummary([{ viewerState: 'checks_running' }, { viewerState: 'working' }]), '2: 1 working, 1 CI running');
});

test('a family rests when none of its parts works, asks or is ready', () => {
    const rests = (...parts) => familyRests(parts.map((part) => (typeof part === 'string' ? { state: part } : part)));

    assert.equal(rests('done', 'merged', 'closed', 'stopped', 'waiting', 'planned'), true);
    for (const state of ['starting', 'working', 'checks', 'needs_you', 'ready', 'failed']) {
        assert.equal(rests('done', state), false, state);
    }
    assert.equal(rests({ state: 'waiting', stateText: 'Yak found problems' }), false);
});

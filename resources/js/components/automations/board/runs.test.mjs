import assert from 'node:assert/strict';
import test from 'node:test';
import { canReplay, replayPlan, runHeadline, runKind, startedChip, stripLabels, stripRuns } from './runs.ts';

const run = (over = {}) => ({ id: 1, state: 'result', isAsking: false, at: '2026-12-17T06:00:00Z', repository: 'acme/app', headline: null, versionNumber: 5, threadId: 't1', threads: [], drafts: [], memory: null, ...over });
const gated = { steps: [{ step: 'ci_timing', settings: {} }], tell: [{ id: 1, name: 'Jane Cooper' }] };
const plain = { steps: [], tell: [] };

test('a run that asks is waiting for you, whatever else its state says', () => {
    assert.equal(runKind(run({ state: 'running', isAsking: true })), 'asked');
    assert.equal(runKind(run({ state: 'quiet' })), 'quiet');
});

test('a run without a headline says what its state means', () => {
    assert.equal(runHeadline(run({ state: 'skipped' })), 'Stopped by the check');
    assert.equal(runHeadline(run({ state: 'quiet', headline: 'Waited for #801 to merge.' })), 'Waited for #801 to merge.');
    assert.equal(runHeadline(run({ state: 'waiting' })), 'Starts when a sandbox frees up');
});

test('the strip shows the newest runs with the oldest on the left', () => {
    const runs = [run({ id: 3 }), run({ id: 2 }), run({ id: 1 })];
    assert.deepEqual(stripRuns(runs, 2).map((one) => one.id), [2, 3]);
});

test('a run that waits for a sandbox has nothing to replay yet', () => {
    assert.equal(canReplay(run({ state: 'waiting' })), false);
    assert.equal(canReplay(run()), true);
});

test('a run that the check stopped lights the check and ends there', () => {
    const steps = replayPlan(gated, run({ state: 'skipped', headline: 'No job got slower.' }), 'Thursday 06:00');
    assert.deepEqual(steps.map((step) => step.to), ['when', 'gate']);
    assert.equal(steps[1].caption, 'No job got slower.');
});

test('a run that went all the way lights the check, the prompt, memory, the threads and the people told', () => {
    const steps = replayPlan(gated, run({
        threads: [{ id: 'a', title: 'x', key: 'k', kind: 'fix', isOpen: true, pullRequest: null }],
        drafts: [{ id: 'd', kind: 'fix', title: 'y', state: 'waiting', skipReason: null }, { id: 'e', kind: 'fix', title: 'z', state: 'waiting', skipReason: null }],
        memory: { seenNumber: 2, savedNumber: 3, before: 'a', after: 'a\nb', note: null },
    }), 'Thursday 06:00');
    assert.deepEqual(steps.map((step) => step.to), ['when', 'gate', 'prompt', 'mem', 'threads', 'tell']);
    assert.equal(steps[3].caption, 'Claude read its memory and changed it (+1)');
    assert.equal(steps[4].caption, 'Started 1 thread, drafted 2 threads for you');
    assert.equal(steps[5].caption, 'Told Jane Cooper');
});

test('without steps the first line goes straight to the prompt', () => {
    const steps = replayPlan(plain, run({ state: 'quiet' }), 'Today');
    assert.deepEqual(steps.map((step) => step.to), ['when', 'prompt', 'mem']);
});

test('a failed run ends at the prompt with the reason', () => {
    const steps = replayPlan(plain, run({ state: 'failed', headline: 'GitHub answered 502.' }), 'Today');
    assert.equal(steps.at(-1).caption, 'It failed: GitHub answered 502.');
});

test('a question lights the box that asks', () => {
    const steps = replayPlan(plain, run({ state: 'running', isAsking: true, headline: 'May I try again?' }), 'Today');
    assert.equal(steps.at(-1).to, 'ask');
});

test('a started thread is told by its pull request first', () => {
    assert.deepEqual(startedChip({ kind: 'fix', isOpen: true, pullRequest: { number: 829, state: 'open' } }), { label: '#829 open', tone: 'brand' });
    assert.deepEqual(startedChip({ kind: 'fix', isOpen: false, pullRequest: { number: 801, state: 'merged' } }), { label: '#801 merged', tone: 'merged' });
    assert.deepEqual(startedChip({ kind: 'fix', isOpen: false, pullRequest: { number: 812, state: 'closed' } }), { label: '#812 closed', tone: 'fail' });
    assert.deepEqual(startedChip({ kind: 'research', isOpen: false, pullRequest: null }), { label: 'reported', tone: 'ok' });
    assert.deepEqual(startedChip({ kind: 'fix', isOpen: true, pullRequest: null }), { label: 'working', tone: 'accent' });
});

test('the labels under the strip name the month at the first square and where it changes, and the time when a day has two runs', () => {
    const at = (month, day, hour = 6) => ({ at: new Date(2026, month, day, hour, 0).toISOString() });
    const labels = stripLabels([at(1, 27), at(1, 28), at(2, 2, 6), at(2, 2, 14)]);

    assert.deepEqual(labels.map((label) => label.day), ['Feb 27', '28', 'Mar 2', '2']);
    assert.deepEqual(labels.map((label) => label.time), [null, null, '6 AM', '2 PM']);
});

test('the end of a replay holds each box it reached and each line it took, and none for a step that stays in a box', async () => {
    const { replayEnd } = await import('./runs.ts');
    const end = replayEnd([
        { from: null, to: 'when', caption: 'a' },
        { from: 'when', to: 'prompt', caption: 'b' },
        { from: 'prompt', to: 'prompt', caption: 'c' },
    ]);
    assert.deepEqual(end, { reached: ['when', 'prompt'], edges: ['when>prompt'] });
});

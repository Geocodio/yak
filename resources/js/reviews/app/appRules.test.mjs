import assert from 'node:assert/strict';
import { test } from 'node:test';
import { canHaveShell, commandsOf, copySteps, isBusy, isWithoutApp, placeOf, shownCase } from './appRules.ts';
import { addOutput, NO_OUTPUT } from './outputText.ts';
import { nextTask, walkStart, withAnswer } from './caseWalk.ts';

const copy = { state: 'running', step: null, startedAt: null, code: null, reason: null, host: 'h', sha: 'a', hasNewCommits: false, shown: null };
const state = { canRun: true, copies: { head: copy, base: null }, picking: { state: 'ready', error: null, notes: [] }, cases: [], ownRequests: [], video: { state: 'none', step: null } };

test('the page asks often only while something changes by itself', () => {
    assert.equal(isBusy(state), false);
    assert.equal(isBusy({ ...state, copies: { head: copy, base: { ...copy, state: 'starting' } } }), true);
    assert.equal(isBusy({ ...state, copies: { head: { ...copy, shown: { status: 'setting' } }, base: null } }), true);
    assert.equal(isBusy({ ...state, ownRequests: [{ state: 'failed' }] }), false);
    assert.equal(isBusy({ ...state, video: { state: 'recording' } }), true);
});

test('a start marks the busy step, and a failed start marks the step that failed', () => {
    const steps = [{ key: 'copy', label: 'Copy the sandbox' }, { key: 'build', label: 'Build this branch' }, { key: 'data', label: 'Set up the case' }];
    const states = (state) => copySteps({ ...copy, state, steps, step: 'build' }).map((step) => step.state);

    assert.deepEqual(states('starting'), ['done', 'current', 'upcoming']);
    assert.deepEqual(states('failed'), ['done', 'failed', 'upcoming']);
});

test('a terminal opens once the checkout and the build are over, and during a wake', () => {
    const steps = ['copy', 'docker', 'branch', 'build', 'probe', 'data'].map((key) => ({ key, label: key }));
    const open = (all, step) => canHaveShell({ ...copy, state: 'starting', steps: all, step });

    assert.deepEqual(steps.filter(({ key }) => open(steps, key)).map(({ key }) => key), ['probe', 'data']);
    const ofWake = steps.filter(({ key }) => key !== 'branch' && key !== 'build');
    assert.deepEqual(ofWake.filter(({ key }) => open(ofWake, key)).map(({ key }) => key), ['docker', 'probe', 'data']);
});

test('new lines of the output come after the earlier ones, and only the last part stays', () => {
    const page = (count) => ({ lines: Array.from({ length: count }, (_, index) => ({ text: `${index}`, isCommand: false })), cursor: 'x', isCut: false });
    const first = addOutput(NO_OUTPUT, page(2));
    const long = addOutput(first, page(2_000));

    assert.deepEqual(addOutput(first, page(1)).lines.map((line) => line.id), [0, 1, 2]);
    assert.equal(long.lines.length, 2_000);
    assert.equal(long.lines[0].id, 2);
    assert.equal(long.isCut, true);
});

test('a place in the app is one line that the server takes', () => {
    assert.equal(placeOf({ selector: 'main >\n  button' }), 'app:main > button');
    assert.equal(placeOf({ selector: 'a'.repeat(2000) }).length, 1000);
});

test('a review opens on its files only when Yak can never run the app', () => {
    const withCode = (code) => ({ ...state, copies: { head: { ...copy, state: 'failed', code }, base: null } });

    assert.deepEqual(['no_recipe', 'refused', 'closed', 'start_failed', 'waiting', null].map((code) => isWithoutApp(withCode(code))), [true, true, true, false, false, false]);
    assert.equal(isWithoutApp(null), false);
    assert.equal(isWithoutApp({ ...state, canRun: false, copies: { head: null, base: null } }), true);
    assert.equal(isWithoutApp({ ...state, copies: { head: null, base: null } }), false);
});

test('what Yak ran belongs to the case that is open', () => {
    const row = { setId: 1, key: 'case-1', kind: 'request', setup: 'php seed.php', command: 'GET /api' };
    const shown = { setId: 1, key: 'case-1', ran: [{ command: 'ran', output: '', ok: true }] };

    assert.deepEqual(commandsOf(row, { ...copy, shown }).map((line) => line.command), ['ran']);
    assert.deepEqual(commandsOf(row, { ...copy, shown: { ...shown, key: 'case-2' } }).map((line) => line.command), ['php seed.php']);
    assert.equal(shownCase({ ...state, cases: [row] }, { ...copy, shown }), row);
    assert.equal(shownCase({ ...state, cases: [] }, { ...copy, shown }), null);
});

test('a case walks its steps, then looks for the texts', () => {
    const steps = [{ do: 'click', text: 'Edit' }, { do: 'open', value: '/b' }];
    let walk = walkStart;

    assert.deepEqual(nextTask(walk, steps), { kind: 'step', id: 0, step: steps[0] });
    assert.equal(withAnswer(walk, steps, { id: 7, error: 'late' }), walk);
    walk = withAnswer(walk, steps, { id: 0, error: null });
    assert.deepEqual(nextTask(walk, steps), { kind: 'open', path: '/b' });
    walk = { ...walk, position: 2 };
    assert.deepEqual(nextTask(walk, steps), { kind: 'expect', id: 2 });
    walk = withAnswer(walk, steps, { id: 2, error: null });
    assert.deepEqual(nextTask(walk, steps), { kind: 'none' });
});

test('a step that fails stops the walk', () => {
    const walk = withAnswer(walkStart, [{ do: 'click', text: 'Edit' }], { id: 0, error: 'The page does not have "Edit".' });

    assert.equal(walk.error, 'The page does not have "Edit".');
    assert.deepEqual(nextTask(walk, [{ do: 'click', text: 'Edit' }]), { kind: 'none' });
});

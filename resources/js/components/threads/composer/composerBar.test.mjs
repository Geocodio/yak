import assert from 'node:assert/strict';
import { test } from 'node:test';
import { composerBar } from './composerBar.ts';

const turn = { steps: 1, limit: null, canAddSteps: false, stepsToAdd: 10, startedAt: '2026-03-02T09:30:00Z', isRunning: true };
const conflicts = (state, canFix = false) => ({ rowId: 7, number: 214, base: 'main', state, since: state === 'pushing' ? '2026-03-02T09:31:00Z' : null, canFix });
const working = (label, since, next = null) => ({ kind: 'working', label, since, next });

test('says what Yak does with the conflicts while a turn runs', () => {
    assert.deepEqual(composerBar({ turn, conflicts: null }, false), working('Yak is working', turn.startedAt));
    assert.deepEqual(composerBar({ turn, conflicts: conflicts('none') }, false), working('Yak is working', turn.startedAt));
    assert.deepEqual(composerBar({ turn, conflicts: conflicts('waiting') }, false), working('Yak is working', turn.startedAt, 'merge conflicts next'));
    assert.deepEqual(composerBar({ turn, conflicts: conflicts('waiting') }, true), working('Yak is working', turn.startedAt, 'merge conflicts queued'));
    assert.deepEqual(composerBar({ turn, conflicts: conflicts('fixing') }, false), working('Fixing merge conflicts', turn.startedAt));
});

test('keeps a bar between the turns and while the fix is pushed', () => {
    assert.deepEqual(composerBar({ turn: null, conflicts: conflicts('waiting') }, false), working('Fixing merge conflicts', null));
    assert.deepEqual(composerBar({ turn: null, conflicts: conflicts('pushing') }, false), working('Pushing', '2026-03-02T09:31:00Z'));
});

test('offers the fix only when nobody works on it and the person may ask', () => {
    assert.deepEqual(composerBar({ turn: null, conflicts: conflicts('none', true) }, false), { kind: 'conflicts', rowId: 7, label: 'Conflicts with main' });
    assert.equal(composerBar({ turn: null, conflicts: conflicts('none') }, false), null);
    assert.equal(composerBar({ turn: { ...turn, isRunning: false }, conflicts: conflicts('none', true) }, false), null);
    assert.equal(composerBar({ turn: null, conflicts: null }, false), null);
    // A page from the release before this one has no such prop.
    assert.equal(composerBar({ turn: null }, false), null);
});

test('says that the changes of a finished turn are not saved yet', () => {
    const savingSince = '2026-03-02T09:32:00Z';

    assert.deepEqual(composerBar({ turn: null, conflicts: null, savingSince }, false), { kind: 'saving', since: savingSince });
    assert.deepEqual(composerBar({ turn: { ...turn, isRunning: false }, conflicts: null, savingSince }, false), { kind: 'saving', since: savingSince });
    assert.deepEqual(composerBar({ turn: null, conflicts: conflicts('none', true), savingSince }, false), { kind: 'saving', since: savingSince });
    assert.deepEqual(composerBar({ turn: null, conflicts: conflicts('pushing'), savingSince }, false), working('Pushing', '2026-03-02T09:31:00Z'));
    assert.deepEqual(composerBar({ turn, conflicts: null, savingSince }, false), working('Yak is working', turn.startedAt, 'earlier changes not saved yet'));
    assert.deepEqual(composerBar({ turn, conflicts: conflicts('waiting'), savingSince }, false), working('Yak is working', turn.startedAt, 'earlier changes not saved yet · merge conflicts next'));
});

test('leaves a failed push to its notice', () => {
    const savingSince = '2026-03-02T09:32:00Z';

    assert.equal(composerBar({ turn: null, conflicts: null, savingSince }, false, 'push_failed'), null);
    assert.deepEqual(composerBar({ turn, conflicts: null, savingSince }, false, 'push_failed'), working('Yak is working', turn.startedAt));
    assert.deepEqual(composerBar({ turn: null, conflicts: null, savingSince }, false, 'publish_held'), { kind: 'saving', since: savingSince });
});

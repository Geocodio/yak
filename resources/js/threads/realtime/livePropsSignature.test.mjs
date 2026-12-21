import assert from 'node:assert/strict';
import { test } from 'node:test';
import { livePropsSignature } from './livePropsSignature.ts';

const thread = (overrides = {}) => ({ status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, pullRequestOpening: null, ownerSide: 'yak', ...overrides });

test('changes when the thread moves between Yak and a computer, so the page reloads its props', () => {
    const onYak = livePropsSignature('t1', { turn: null, thread: thread() });
    const onDevice = livePropsSignature('t1', { turn: null, thread: thread({ ownerSide: 'device' }) });

    assert.notEqual(onYak, onDevice);
});

test('stays the same when nothing behind the props changed', () => {
    assert.equal(livePropsSignature('t1', { turn: null, thread: thread() }), livePropsSignature('t1', { turn: null, thread: thread() }));
});

test('changes when a fresh diff is stored, so the header totals reload', () => {
    assert.notEqual(livePropsSignature('t1', { turn: null, thread: thread(), diffVersion: 0 }), livePropsSignature('t1', { turn: null, thread: thread(), diffVersion: 1 }));
});

test('changes when the cards above the composer change, so the page reloads its props', () => {
    assert.notEqual(livePropsSignature('t1', { turn: null, thread: thread({ showKey: 'a1' }) }), livePropsSignature('t1', { turn: null, thread: thread({ showKey: 'b2' }) }));
});

test('changes when a decision is raised or answered, so the queue reloads, and not for a preference', () => {
    const decision = (state, choice = null) => ({ data: { id: 3, state, choice } });
    const sign = (decisions) => livePropsSignature('t1', { turn: null, thread: thread(), decisions });

    assert.notEqual(sign([]), sign([decision('open')]));
    assert.notEqual(sign([decision('open')]), sign([decision('settled', 'first')]));
    assert.equal(sign([decision('variants', 'both')]), sign([decision('variants', 'both')]));
});

test('changes when a step is held or answered, so the held steps reload', () => {
    assert.notEqual(livePropsSignature('t1', { turn: null, thread: thread(), holdVersion: 0 }), livePropsSignature('t1', { turn: null, thread: thread(), holdVersion: 1 }));
});

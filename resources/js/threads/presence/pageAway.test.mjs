import assert from 'node:assert/strict';
import { test } from 'node:test';
import { watchPageAway } from './pageAway.ts';

function fake() {
    const state = { visibilityState: 'visible', listener: null, timers: [], calls: [] };
    const target = {
        get visibilityState() {
            return state.visibilityState;
        },
        addEventListener: (_type, listener) => (state.listener = listener),
        removeEventListener: () => (state.listener = null),
    };
    const timers = {
        setTimeout: (callback, ms) => (state.timers.push({ callback, ms, live: true }), state.timers.length - 1),
        clearTimeout: (id) => (state.timers[id].live = false),
    };
    const change = (visibilityState) => ((state.visibilityState = visibilityState), state.listener());

    return { state, target, timers, change };
}

test('is away only after the delay while hidden, and back at once when shown', () => {
    const f = fake();
    watchPageAway(f.target, (away) => f.state.calls.push(away), 60_000, f.timers);
    assert.deepEqual(f.state.calls, [false]);

    f.change('hidden');
    assert.equal(f.state.timers[0].ms, 60_000);
    assert.deepEqual(f.state.calls, [false]);

    f.state.timers[0].callback();
    assert.deepEqual(f.state.calls, [false, true]);

    f.change('visible');
    assert.deepEqual(f.state.calls, [false, true, false]);
});

test('a page shown before the delay never goes away', () => {
    const f = fake();
    watchPageAway(f.target, (away) => f.state.calls.push(away), 60_000, f.timers);
    f.change('hidden');
    f.change('visible');

    assert.equal(f.state.timers[0].live, false);
});

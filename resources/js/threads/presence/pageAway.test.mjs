import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createAwayReporter, watchPageAway } from './pageAway.ts';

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

test('stopping cancels the timer and removes the listener', () => {
    const f = fake();
    const stop = watchPageAway(f.target, (away) => f.state.calls.push(away), 60_000, f.timers);
    f.change('hidden');
    stop();

    assert.equal(f.state.timers[0].live, false);
    assert.equal(f.state.listener, null);
});

test('the reporter sends a change only, and release clears a flag that is still set', () => {
    const sent = [];
    const reporter = createAwayReporter((away) => sent.push(away));
    reporter.report(false);
    reporter.report(true);
    reporter.report(true);
    reporter.release();
    reporter.release();

    assert.deepEqual(sent, [true, false]);
});

test('a thread change while the timer runs cancels it and sends nothing for the old thread', () => {
    const f = fake();
    const sent = [];
    const reporter = createAwayReporter((away) => sent.push(away));
    const stop = watchPageAway(f.target, reporter.report, 60_000, f.timers);
    f.change('hidden');
    stop();
    reporter.release();

    assert.deepEqual(sent, []);
    assert.equal(f.state.timers[0].live, false);
});

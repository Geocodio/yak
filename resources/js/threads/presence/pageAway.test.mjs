import assert from 'node:assert/strict';
import { test } from 'node:test';
import { watchPageAway, watchViewing } from './pageAway.ts';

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

test('joins while shown, leaves after the delay hidden, and joins again at once when shown', () => {
    const f = fake();
    const log = [];
    watchViewing(f.target, () => (log.push('join'), () => log.push('leave')), 60_000, f.timers);
    assert.deepEqual(log, ['join']);

    f.change('hidden');
    assert.deepEqual(log, ['join']);

    f.state.timers[0].callback();
    assert.deepEqual(log, ['join', 'leave']);

    f.change('visible');
    assert.deepEqual(log, ['join', 'leave', 'join']);
});

test('a zero delay leaves the moment the page is hidden, with no timer', () => {
    const f = fake();
    const log = [];
    watchViewing(f.target, () => (log.push('join'), () => log.push('leave')), 0, f.timers);
    f.change('hidden');

    assert.deepEqual(log, ['join', 'leave']);
    assert.equal(f.state.timers.length, 0);

    f.change('visible');
    assert.deepEqual(log, ['join', 'leave', 'join']);
});

test('a page shown again before the delay never leaves', () => {
    const f = fake();
    const log = [];
    watchViewing(f.target, () => (log.push('join'), () => log.push('leave')), 60_000, f.timers);
    f.change('hidden');
    f.change('visible');

    assert.deepEqual(log, ['join']);
});

test('a page that opens hidden joins only once shown', () => {
    const f = fake();
    f.state.visibilityState = 'hidden';
    const log = [];
    watchViewing(f.target, () => (log.push('join'), () => log.push('leave')), 60_000, f.timers);
    assert.deepEqual(log, []);

    f.change('visible');
    assert.deepEqual(log, ['join']);
});

test('stopping leaves a joined page and cancels the timer', () => {
    const f = fake();
    const log = [];
    const stop = watchViewing(f.target, () => (log.push('join'), () => log.push('leave')), 60_000, f.timers);
    f.change('hidden');
    stop();

    assert.deepEqual(log, ['join', 'leave']);
    assert.equal(f.state.timers[0].live, false);
    assert.equal(f.state.listener, null);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { compactMeter, contextMeter, formatTokens, windowFor } from './contextWindow.ts';

const usage = (tokens) => ({ tokens, input: 0, cacheRead: tokens, cacheCreation: 0 });

test('formats token counts', () => {
    assert.equal(formatTokens(950), '950');
    assert.equal(formatTokens(62_400), '62k');
    assert.equal(formatTokens(200_000), '200k');
    assert.equal(formatTokens(1_000_000), '1M');
    assert.equal(formatTokens(1_500_000), '1.5M');
});

test('hides the meter until something is measured', () => {
    assert.equal(contextMeter(null, 200_000), null);
    assert.equal(contextMeter(usage(0), 200_000), null);
});

test('turns amber at 80% and full at 95%', () => {
    assert.deepEqual(contextMeter(usage(62_000), 200_000), { tokens: 62_000, window: 200_000, percent: 31, label: '62k / 200k', tone: 'normal' });
    assert.equal(contextMeter(usage(159_999), 200_000).tone, 'normal');
    assert.equal(contextMeter(usage(160_000), 200_000).tone, 'near');
    assert.equal(contextMeter(usage(190_000), 200_000).tone, 'full');
    assert.equal(contextMeter(usage(250_000), 200_000).percent, 100);
});

test('picks the window of the selected model and falls back to the default', () => {
    const windows = { default: 200_000, sonnet: 1_000_000 };
    assert.equal(windowFor(windows, 'sonnet'), 1_000_000);
    assert.equal(windowFor(windows, 'unknown'), 200_000);
    assert.equal(windowFor(windows, null), 200_000);
});

import { stepMeter } from './contextWindow.ts';

test('stepMeter reads a turn with no limit and one near its limit', () => {
    assert.equal(stepMeter(null), null);
    assert.equal(stepMeter({ steps: 1, limit: null, canAddSteps: false, stepsToAdd: 300 }).label, '1 step');
    assert.deepEqual(stepMeter({ steps: 142, limit: null, canAddSteps: false, stepsToAdd: 300 }), { steps: 142, limit: null, percent: null, label: '142 steps', tone: 'normal' });
    assert.equal(stepMeter({ steps: 239, limit: 300, canAddSteps: true, stepsToAdd: 300 }).tone, 'normal');
    assert.deepEqual(stepMeter({ steps: 262, limit: 300, canAddSteps: true, stepsToAdd: 300 }), { steps: 262, limit: 300, percent: 87, label: '262 / 300 steps', tone: 'near' });
});

test('the auto-compact threshold sits on the window and turns amber close to it', () => {
    const on = { threshold: 167_000, enabled: true, model: 'claude-opus-5-5' };
    assert.deepEqual(compactMeter(on, contextMeter(usage(62_140), 200_000)), { threshold: 167_000, tokens: 62_140, left: 104_860, percentOfWindow: 84, percentOfThreshold: 37, tone: 'normal' });
    assert.equal(compactMeter(on, contextMeter(usage(158_400), 200_000)).tone, 'near');
    assert.equal(compactMeter(on, contextMeter(usage(180_000), 200_000)).left, 0);
    assert.equal(compactMeter(on, contextMeter(usage(62_000), 100_000)).percentOfWindow, 100);
});

test('no auto-compact meter when it is off, unread or nothing is measured', () => {
    assert.equal(compactMeter(null, contextMeter(usage(62_000), 200_000)), null);
    assert.equal(compactMeter({ threshold: 167_000, enabled: false, model: null }, contextMeter(usage(62_000), 200_000)), null);
    assert.equal(compactMeter({ threshold: null, enabled: true, model: null }, contextMeter(usage(62_000), 200_000)), null);
    assert.equal(compactMeter({ threshold: 167_000, enabled: true, model: null }, null), null);
});

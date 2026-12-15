import assert from 'node:assert/strict';
import test from 'node:test';
import { isStepListShown, stepStates } from './sendSteps.ts';

test('the first step is current until the job names another', () => {
    assert.deepEqual(stepStates(null), ['current', 'upcoming', 'upcoming']);
    assert.deepEqual(stepStates('Preparing GitHub access'), ['done', 'current', 'upcoming']);
    assert.deepEqual(stepStates('Starting the turn'), ['done', 'done', 'current']);
});

test('the step list waits 400 ms', () => {
    const startedAt = '2026-12-15T10:00:00.000Z';

    assert.equal(isStepListShown(startedAt, Date.parse(startedAt) + 399), false);
    assert.equal(isStepListShown(startedAt, Date.parse(startedAt) + 400), true);
});

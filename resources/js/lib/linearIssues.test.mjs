import assert from 'node:assert/strict';
import { test } from 'node:test';
import { stateDotClass, ticketCountLabel } from './linearIssues.ts';

test('the count label names the noun only for none', () => {
    assert.equal(ticketCountLabel(0), 'Linear ticket');
    assert.equal(ticketCountLabel(1), '1 ticket');
    assert.equal(ticketCountLabel(3), '3 tickets');
});

test('the dot follows the state type', () => {
    assert.equal(stateDotClass('started'), 'bg-warn');
    assert.equal(stateDotClass('completed'), 'bg-merged');
    assert.equal(stateDotClass('canceled'), 'bg-faint');
    assert.equal(stateDotClass('unstarted'), 'border border-idle');
    assert.equal(stateDotClass(null), 'border border-idle');
});

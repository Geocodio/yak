import assert from 'node:assert/strict';
import test from 'node:test';
import { firstToReset, nearLimit, usageLine } from './accountWords.ts';

const now = new Date(2026, 0, 5, 9, 0);
const at = (hour) => new Date(2026, 0, 5, hour, 0).toISOString();
const account = (change = {}) => ({ id: 1, name: 'Personal', isCurrent: false, isShared: false, state: 'ready', hasLimit: true, fiveHour: 8, week: 12, resetsAt: null, ...change });

test('says what an account has used, or why it cannot be picked', () => {
    assert.equal(usageLine(account(), now), '5-hour 8% · week 12% used');
    assert.equal(usageLine(account({ fiveHour: null }), now), 'week 12% used');
    assert.equal(usageLine(account({ fiveHour: null, week: null }), now), 'No usage read yet');
    assert.equal(usageLine(account({ hasLimit: false }), now), 'API key, no usage limit');
    assert.equal(usageLine(account({ state: 'unusable' }), now), 'Needs a new secret');
    assert.match(usageLine(account({ state: 'at_limit', resetsAt: at(13) }), now), /^At its limit\. Resets at 1:00/);
});

test('warns from 90% of the limit that is closest', () => {
    assert.equal(nearLimit(account({ fiveHour: 89, week: 40 })), null);
    assert.equal(nearLimit(account({ fiveHour: 92, week: 40 })), '92% of the 5-hour limit used');
    assert.equal(nearLimit(account({ fiveHour: 91, week: 95 })), '95% of the weekly limit used');
    assert.equal(nearLimit(account({ fiveHour: null, week: null })), null);
});

test('names the account that resets first only when no other account can take over', () => {
    const late = account({ id: 2, state: 'at_limit', resetsAt: at(15) });
    const early = account({ id: 3, state: 'at_limit', resetsAt: at(11) });
    const current = account({ id: 1, isCurrent: true, state: 'at_limit', resetsAt: at(10) });

    assert.equal(firstToReset([current, late, early, account({ id: 5, state: 'unusable' })]).id, 3);
    assert.equal(firstToReset([current, late, account({ id: 4 })]), null);
    assert.equal(firstToReset([current]), null);
});

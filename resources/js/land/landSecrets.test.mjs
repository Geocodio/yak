import assert from 'node:assert/strict';
import { test } from 'node:test';
import { secretsAt } from './landSecrets.ts';

const at = (date, time = 'day', installedOn = null) => secretsAt(new Date(date), time, installedOn);

test('the calendar brings fireworks, snow and a hat', () => {
    assert.deepEqual(at('2027-03-02T12:00:00'), { hasFireworks: false, hasSnow: false, hasHat: false, yeti: null });
    assert.equal(at('2027-01-01T12:00:00').hasFireworks, true);
    assert.equal(at('2027-12-09T12:00:00').hasSnow, true);
    assert.equal(at('2027-03-02T12:00:00', 'day', '2026-03-02').hasHat, true);
    assert.equal(at('2026-03-02T12:00:00', 'day', '2026-03-02').hasHat, false, 'the first day is no anniversary');
    assert.equal(at('2027-03-03T12:00:00', 'day', '2026-03-02').hasHat, false);
});

test('the yeti is out on a few nights, and on every Halloween', () => {
    assert.equal(at('2027-03-02T22:06:00', 'night').yeti, 'plain');
    assert.equal(at('2027-03-02T22:07:00', 'night').yeti, null);
    assert.equal(at('2027-03-02T12:06:00', 'day').yeti, null);
    assert.equal(at('2027-10-31T22:07:00', 'night').yeti, 'pumpkin');
    assert.equal(at('2027-10-31T12:06:00', 'day').yeti, null);
});

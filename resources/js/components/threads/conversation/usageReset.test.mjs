import assert from 'node:assert/strict';
import test from 'node:test';
import { resetLabel } from './usageReset.ts';

test('names the day only when the limit resets on another day', () => {
    const now = new Date(2026, 0, 6, 9, 0);

    assert.match(resetLabel(new Date(2026, 0, 6, 13, 0).toISOString(), now), /^Resets at /);
    assert.match(resetLabel(new Date(2026, 0, 9, 13, 0).toISOString(), now), /^Resets \S+ at /);
});

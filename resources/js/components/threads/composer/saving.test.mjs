import assert from 'node:assert/strict';
import { test } from 'node:test';
import { missingFilesSince, savingWait } from './saving.ts';

const since = '2026-03-02T09:30:00Z';
const after = (seconds) => Date.parse(since) + seconds * 1000;

test('is slow after a minute and counts in minutes', () => {
    assert.equal(savingWait(since, after(59)).isSlow, false);
    assert.deepEqual(savingWait(since, after(60)), { isSlow: true, waited: '1m' });
    assert.deepEqual(savingWait(since, after(29 * 60 + 59)), { isSlow: true, waited: '29m' });
    assert.deepEqual(savingWait(since, after(64 * 60)), { isSlow: true, waited: '1h 04m' });
    // The clock of this computer can be behind the server's.
    assert.equal(savingWait(since, after(-5)).isSlow, false);
});

test('misses files only until a diff from after the turn is stored', () => {
    assert.equal(missingFilesSince(null, null), null);
    assert.equal(missingFilesSince(since, null), since);
    assert.equal(missingFilesSince(since, { capturedAt: '2026-03-02T09:12:00Z' }), since);
    assert.equal(missingFilesSince(since, { capturedAt: since }), null);
    assert.equal(missingFilesSince(since, { capturedAt: '2026-03-02T09:30:04Z' }), null);
});

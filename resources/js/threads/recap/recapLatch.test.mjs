import assert from 'node:assert/strict';
import { test } from 'node:test';
import { dismissedRecaps, nextRecapLatch, recapKey } from './recapLatch.ts';

const recap = (afterSequence, lastSequence) => ({ since: '2026-12-05T14:55:00Z', afterSequence, items: [{ kind: 'request', at: '2026-12-05T15:00:00Z', person: null, text: 'x', sequence: lastSequence }], hasEarlier: false });

test('the first value of a visit is kept when a later value arrives', () => {
    const first = nextRecapLatch(null, 'a', recap(4, 6));
    const later = nextRecapLatch(first, 'a', recap(9, 12));

    assert.equal(later.recap?.afterSequence, 4);
});

test('a first null is kept when a later value arrives', () => {
    const first = nextRecapLatch(null, 'a', null);

    assert.equal(nextRecapLatch(first, 'a', recap(9, 12)).recap, null);
});

test('the first value is kept when a later null arrives', () => {
    const first = nextRecapLatch(null, 'a', recap(4, 6));

    assert.equal(nextRecapLatch(first, 'a', null).recap?.afterSequence, 4);
});

test('another thread takes its own value', () => {
    const first = nextRecapLatch(null, 'a', recap(4, 6));
    const other = nextRecapLatch(first, 'b', recap(1, 2));

    assert.deepEqual([other.threadId, other.recap?.afterSequence], ['b', 1]);
});

test('the key differs for two visits with new items and for a first visit', () => {
    assert.notEqual(recapKey('a', recap(4, 6)), recapKey('a', recap(9, 12)));
    assert.equal(recapKey('a', recap(null, 6)), 'a:first:6');
    assert.equal(recapKey('a', { ...recap(4, 6), items: [] }), 'a:4:0');
});

test('a dismissed key stays dismissed for the page session', () => {
    dismissedRecaps.add(recapKey('a', recap(4, 6)));

    assert.equal(dismissedRecaps.has(recapKey('a', recap(4, 6))), true);
    assert.equal(dismissedRecaps.has(recapKey('a', recap(9, 12))), false);
});

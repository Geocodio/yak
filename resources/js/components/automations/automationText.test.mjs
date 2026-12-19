import assert from 'node:assert/strict';
import { test } from 'node:test';
import { stripSlots, stripSummary, whoLine } from './automationText.ts';

const mark = (id, state) => ({ id, state, headline: null, at: '2026-12-12T10:00:00Z', threadId: null });

test('the strip always has 24 slots, oldest first, padded on the left', () => {
    const slots = stripSlots([mark(3, 'result'), mark(2, 'quiet'), mark(1, 'quiet')]);

    assert.equal(slots.length, 24);
    assert.deepEqual(slots.slice(0, 21), Array(21).fill(null));
    assert.deepEqual(slots.slice(21).map((slot) => slot.id), [1, 2, 3]);
});

test('the strip is described in words for a screen reader', () => {
    assert.equal(stripSummary([]), 'No runs yet');
    assert.equal(stripSummary([mark(2, 'result'), mark(1, 'quiet')]), 'Last 2 runs: 1 found something, 1 nothing to report');
});

test('who it is for says what the choice means', () => {
    assert.equal(whoLine(true, true, true), 'Only you see it and the threads it opens.');
    assert.match(whoLine(true, false, true), /Team needs a shared account/);
    assert.equal(whoLine(false, true, true), 'Everyone sees it and the threads it opens.');
    assert.match(whoLine(false, true, false), /Only the person who set it up/);
});

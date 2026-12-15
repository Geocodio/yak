import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mayLines, worksIn, stripSlots, stripSummary, isDraftIncomplete } from './automationText.ts';

const mark = (id, state) => ({ id, state, headline: null, at: '2026-12-12T10:00:00Z', threadId: null });
const row = (extra = {}) => ({ name: 'A', prompt: 'p', trigger: 'time', check: null, repository: null, tell: [], allowedWrites: [], ...extra });
const analytics = { id: 1, name: 'Analytics', slug: 'analytics', tools: [{ name: 'read_report', description: '', isRead: true }, { name: 'archive', description: '', isRead: false }] };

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

test('a write tool asks first until the card allowed it by name', () => {
    assert.deepEqual(mayLines(row(), [analytics]).asksFirst, ['Change things in Analytics']);
    assert.deepEqual(mayLines(row({ allowedWrites: ['analytics.archive'] }), [analytics]).asksFirst, []);
    assert.ok(mayLines(row({ allowedWrites: ['analytics.archive'] }), [analytics]).allowed.includes('Archive in Analytics'));
});

test('a draft that Yak could not read is incomplete', () => {
    assert.equal(isDraftIncomplete(row({ name: '' })), true);
    assert.equal(isDraftIncomplete(row({ trigger: 'check' })), true);
    assert.equal(isDraftIncomplete(row()), false);
});

test('a built-in job says in how many repositories it works', () => {
    const repositories = (...excluded) => excluded.map((isExcluded) => ({ isExcluded }));

    assert.deepEqual(worksIn([]), { label: 'No repositories yet', tag: null });
    assert.deepEqual(worksIn(repositories(false)), { label: 'All', tag: '1 repository' });
    assert.deepEqual(worksIn(repositories(false, true, false)), { label: '2', tag: 'of 3 repositories' });
    assert.deepEqual(worksIn(repositories(true, true)), { label: 'None', tag: 'of 2 repositories' });
});

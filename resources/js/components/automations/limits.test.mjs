import assert from 'node:assert/strict';
import { test } from 'node:test';
import { ceilingHint, cutAtCeiling, DIGEST_CHANNELS, isChanged, isClockTime, LIMIT_ROWS, readLimit } from './limits.ts';

test('every limit has its own key and only three have a ceiling', () => {
    assert.equal(new Set(LIMIT_ROWS.map((row) => row.key)).size, LIMIT_ROWS.length);
    assert.deepEqual(LIMIT_ROWS.filter((row) => row.hasCeiling).map((row) => row.key), ['runs_per_day', 'threads_per_run', 'open_at_once']);
});

test('a typed limit is a whole number of at least one', () => {
    assert.equal(readLimit('4'), 4);
    assert.equal(readLimit(' 12 '), 12);
    for (const text of ['', '0', '-1', '2.5', 'four']) {
        assert.equal(readLimit(text), null, text);
    }
});

test('a change is seen whatever the order of the keys', () => {
    const saved = { defaults: { runs_per_day: 4, event_batch: 'day' }, ceilings: { runs_per_day: 12 } };

    assert.equal(isChanged({ defaults: { event_batch: 'day', runs_per_day: 4 }, ceilings: { runs_per_day: 12 } }, saved), false);
    assert.equal(isChanged({ defaults: { event_batch: 'hour', runs_per_day: 4 }, ceilings: { runs_per_day: 12 } }, saved), true);
    assert.equal(isChanged({ defaults: saved.defaults, ceilings: { runs_per_day: 8 } }, saved), true);
});

test('a default is cut at its ceiling, and a limit without one is left alone', () => {
    assert.equal(cutAtCeiling('runs_per_day', 20, { runs_per_day: 12 }), 12);
    assert.equal(cutAtCeiling('runs_per_day', 6, { runs_per_day: 12 }), 6);
    assert.equal(cutAtCeiling('same_work_days', 90, { runs_per_day: 12 }), 90);
    assert.equal(ceilingHint('runs_per_day', { runs_per_day: 12 }), 'Yak allows up to 12');
    assert.equal(ceilingHint('same_work_days', { runs_per_day: 12 }), null);
});

test('a digest time is a clock time and the channels match the server', () => {
    assert.equal(isClockTime('08:30'), true);
    assert.equal(isClockTime('24:00'), false);
    assert.equal(isClockTime('8:30'), false);
    assert.deepEqual(DIGEST_CHANNELS.map((channel) => channel.value), ['yak', 'slack', 'email']);
});

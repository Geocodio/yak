import assert from 'node:assert/strict';
import { test } from 'node:test';
import { barOf, elapsedOf, percentOf, roughDuration, timeScale, totalsOf, wallClockOf } from './boardTime.ts';

const at = (minute) => new Date(Date.UTC(2026, 0, 5, 12, minute)).toISOString();
const ms = (minute) => Date.parse(at(minute));
const span = (kind, from, to) => ({ kind, from: at(from), to: to === null ? null : at(to) });

test('the scale runs from the first span to the last end, or to now while something runs', () => {
    const rows = [{ spans: [span('waiting', 1, 2), span('working', 2, 8)] }, { spans: [span('working', 3, null)] }];
    const scale = timeScale(rows, ms(11));

    assert.equal(scale.from, ms(1));
    assert.equal(scale.to, ms(11));
    assert.deepEqual(scale.ticks, [ms(2), ms(4), ms(6), ms(8), ms(10)]);
    assert.equal(timeScale([{ spans: [] }], ms(11)), null);
});

test('a long stretch keeps few ticks on round times', () => {
    const scale = timeScale([{ spans: [span('working', 0, 60 * 24 * 40)] }], ms(0));

    assert.ok(scale.ticks.length > 0 && scale.ticks.length <= 6);
    assert.equal(new Date(scale.ticks[0]).getMinutes(), 0);
});

test('a bar sits where its times are and never leaves the lane', () => {
    const scale = timeScale([{ spans: [span('working', 0, 10)] }], ms(10));

    assert.deepEqual(barOf(scale, span('working', 5, 10), ms(10)), { left: 50, width: 50 });
    assert.deepEqual(barOf(scale, span('checks', 5, null), ms(7)), { left: 50, width: 20 });
    assert.equal(percentOf(scale, ms(99)), 100);
    assert.equal(barOf(scale, span('working', 5, 4), ms(10)).width, 0);
});

test('the table adds up each kind', () => {
    const row = { spans: [span('waiting', 0, 1), span('working', 1, 4), span('working', 6, null)] };

    assert.deepEqual(totalsOf(row, ms(8)), { waiting: 60_000, working: 300_000, checks: 0, recording: 0 });
});

test('durations are rounded so that they do not flicker', () => {
    assert.equal(roughDuration(20_000), 'under 1 min');
    assert.equal(roughDuration(89_000), '1 min');
    assert.equal(roughDuration(65 * 60_000), '1 h 5 min');
    assert.equal(roughDuration(120 * 60_000), '2 h');
    assert.equal(roughDuration(26 * 60 * 60_000), '1 day');
});

test('the time of the whole work runs while a row is live', () => {
    const row = (startedAt, finishedAt) => ({ startedAt: startedAt === null ? null : at(startedAt), finishedAt: finishedAt === null ? null : at(finishedAt) });

    assert.equal(elapsedOf([row(1, 3), row(2, 9)], ms(30)), 8 * 60_000);
    assert.equal(elapsedOf([row(1, 3), row(2, null)], ms(30)), 29 * 60_000);
    assert.equal(elapsedOf([row(null, null)], ms(30)), null);
});

test('the whole job does one thing at a time: work beats checks, checks beat waiting', () => {
    const rows = [{ spans: [span('waiting', 0, 2), span('working', 2, 6), span('checks', 6, 9)] }, { spans: [span('working', 4, 7), span('waiting', 7, null)] }];

    assert.deepEqual(wallClockOf(rows, ms(12)), { working: 5 * 60_000, checks: 2 * 60_000, waiting: 5 * 60_000, total: 12 * 60_000 });
    assert.equal(wallClockOf([{ spans: [] }], ms(1)), null);
});

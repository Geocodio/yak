import assert from 'node:assert/strict';
import { test } from 'node:test';
import { formatBytes, formatDayLabel, formatFullTimestamp, formatNumber, formatWhen } from './format.ts';

const now = new Date(2026, 10, 17, 15, 0);
const at = (year, month, day, hour, minute) => new Date(year, month, day, hour, minute).toISOString();

test('today shows the clock time only', () => {
    assert.equal(formatWhen(at(2026, 10, 17, 10, 37), now), '10:37 AM');
});

test('yesterday is named', () => {
    assert.equal(formatWhen(at(2026, 10, 16, 16, 12), now), 'Yesterday 4:12 PM');
});

test('an older date this year shows month and day', () => {
    assert.equal(formatWhen(at(2026, 10, 3, 16, 12), now), 'Nov 3 4:12 PM');
});

test('a date in another year shows the year', () => {
    assert.equal(formatWhen(at(2025, 10, 3, 16, 12), now), 'Nov 3, 2025 4:12 PM');
});

test('the full timestamp names the day, date, time and age', () => {
    assert.equal(formatFullTimestamp(at(2026, 10, 17, 12, 59), now.getTime()), 'Tuesday, November 17, 2026 at 12:59 PM · 2 hours ago');
});

test('the day label names today and yesterday by the local calendar day', () => {
    assert.equal(formatDayLabel(at(2026, 10, 17, 0, 5), now), 'Today');
    assert.equal(formatDayLabel(at(2026, 10, 16, 23, 55), now), 'Yesterday');
});

test('the day label shows the weekday and date, with the year in another year', () => {
    assert.equal(formatDayLabel(at(2026, 10, 3, 16, 12), now), 'Tuesday, Nov 3');
    assert.equal(formatDayLabel(at(2025, 10, 3, 16, 12), now), 'Monday, Nov 3, 2025');
});

test('formatBytes counts in 1024s and switches unit at the borders', () => {
    assert.equal(formatBytes(0), '0 B');
    assert.equal(formatBytes(1023), '1023 B');
    assert.equal(formatBytes(1024), '1 KB');
    assert.equal(formatBytes(14 * 1024), '14 KB');
    assert.equal(formatBytes(1024 * 1024 - 1), '1024 KB');
    assert.equal(formatBytes(1024 * 1024), '1.0 MB');
    assert.equal(formatBytes(5 * 1024 * 1024), '5.0 MB');
    assert.equal(formatBytes(10 * 1024 * 1024), '10 MB');
    assert.equal(formatBytes(128 * 1024 ** 3), '128 GB');
    assert.equal(formatBytes(1800 * 1024 ** 3), '1.8 TB');
});

test('a small number keeps its digits, and a large one reads as a count', () => {
    assert.deepEqual([0, 0.042, 0.008, 1.04, 42, 1204, 1204.56, -0.5, null, Number.NaN].map((n) => formatNumber(n)), ['0', '0.042', '0.008', '1.04', '42', '1,204', '1,204.6', '-0.5', formatNumber(Infinity), formatNumber(Infinity)]);
});

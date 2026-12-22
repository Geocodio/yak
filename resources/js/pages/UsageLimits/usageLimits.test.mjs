import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cardPace, cardState, chartModel, coverUntilText, usageSummary, chartSub, formatSpan, historyProgress, meterViews, miniPeaks, nearestSnap, NARROW_LAYOUT, severity, summarise, weekRows, WIDE_LAYOUT } from './usageLimits.ts';

process.env.TZ = 'UTC';

const now = Date.parse('2026-12-15T14:52:00Z');
const iso = (offsetMinutes) => new Date(now + offsetMinutes * 60_000).toISOString();
const week = (index, used, extra = {}) => ({ startsAt: iso(-(5 - index) * 7 * 1440 + 1440 * 2), endsAt: iso(-(4 - index) * 7 * 1440 + 1440 * 2), used, isCurrent: index === 4, limitReached: used >= 100, waitMinutes: 0, ...extra });
const windowAt = (offsetMinutes, peak, extra = {}) => ({ startsAt: iso(offsetMinutes), endsAt: iso(offsetMinutes + 300), lastReadAt: iso(offsetMinutes + 200), peak, limitReached: peak >= 100, waitMinutes: 0, weeklyAfter: 40, ...extra });
const account = (extra = {}) => ({
    id: 1, name: 'Yak', icon: 'bot', color: 'slate', isShared: true, status: 'active', blockedThreads: 0, readAt: iso(-1), hasFiveHour: true,
    current: { fiveHour: { percent: 93, resetsAt: iso(48), status: 'allowed', recordedAt: iso(-1), isReset: false }, sevenDay: { percent: 81, resetsAt: iso(1440 * 2), status: 'allowed', recordedAt: iso(-1), isReset: false }, fable: null },
    coverUntil: null, cover: null, covering: [],
    pace: { runsOutAt: iso(1440 * 2 - 13 * 60), endPercent: null },
    weeks: [week(0, 88), week(1, 100, { waitMinutes: 120 }), week(2, 72), week(3, 96), week(4, 81)],
    windows: [windowAt(-20000, 95), windowAt(-9000, 100, { waitMinutes: 35 }), windowAt(-5000, 40), windowAt(-300, 93)],
    weeklySeries: [{ at: iso(-12000), percent: 20 }, { at: iso(-6000), percent: 55 }, { at: iso(-30), percent: 81 }],
    ...extra,
});

test('formats spans with the two largest units', () => {
    assert.equal(formatSpan(48), '48 min');
    assert.equal(formatSpan(60), '1 h');
    assert.equal(formatSpan(138), '2 h 18 min');
    assert.equal(formatSpan(24 * 60 + 18 * 60), '1 d 18 h');
    assert.equal(formatSpan(2 * 24 * 60 + 20), '2 d');
    assert.equal(formatSpan(-5), '0 min');
});

test('colours a meter by how full it is', () => {
    assert.deepEqual([0, 74, 75, 89, 90, 100].map(severity), ['info', 'info', 'warn', 'warn', 'fail', 'fail']);
});

test('reads both meters of a card and counts a passed reset as 0%', () => {
    const [five, weekly] = meterViews(account(), now);
    assert.equal(five.percent, 93);
    assert.equal(five.resetText, 'Resets in 48 min, at 15:40');
    assert.match(weekly.resetText, /^Resets \w{3} at \d\d:\d\d, in 2 d$/);

    const stale = account({ current: { ...account().current, fiveHour: { ...account().current.fiveHour, resetsAt: iso(-10) } } });
    const [reset] = meterViews(stale, now);
    assert.equal(reset.percent, 0);
    assert.equal(reset.resetText, 'Reset at 14:42. Nothing has run since.');
});

test('shows only the weekly meter of a plan without a 5-hour limit', () => {
    assert.deepEqual(meterViews(account({ hasFiveHour: false, current: { fiveHour: null, sevenDay: account().current.sevenDay } }), now).map((view) => view.key), ['seven_day']);
});

test('chooses the chip and the read line of a card', () => {
    assert.equal(cardState(account(), now).chip.label, 'Near limit');
    assert.equal(cardState(account(), now).readText, 'Read 1 min ago');
    const full = account({ current: { ...account().current, fiveHour: { ...account().current.fiveHour, percent: 100 } } });
    assert.equal(cardState(full, now).chip.label, 'Limit reached');
    assert.equal(cardState(full, now).atLimit, true);
    const idle = cardState(account({ readAt: iso(-102) }), now);
    assert.equal(idle.isFresh, false);
    assert.equal(idle.readText, 'Last read 1 h 42 min ago, no tasks since');
    assert.equal(cardState(account({ status: 'invalid' }), now).chip.label, 'Stopped working');
    assert.equal(cardState(account({ current: { fiveHour: null, sevenDay: null }, readAt: null }), now).hasReading, false);
});

test('words the pace of the week', () => {
    assert.match(cardPace(account(), now).text, /^At this pace it runs out around \w{3} \d\d:\d\d, 13 h before it resets\.$/);
    const calm = account({ pace: { runsOutAt: null, endPercent: 85 } });
    assert.deepEqual(cardPace(calm, now), { kind: 'calm', text: 'On pace to end the week near 85%.' });
    assert.match(chartSub(calm, now), /^Weekly limit resets \w{3} at \d\d:\d\d\. On pace for about 85% at the reset\.$/);
    assert.equal(cardPace(account({ pace: null }), now), null);
});

test('counts what is above the threshold', () => {
    const at = (threshold) => summarise(account(), threshold);
    assert.deepEqual([at(75).windowsAbove, at(90).windowsAbove, at(100).windowsAbove], [3, 3, 1]);
    assert.deepEqual([at(75).weeksAbove, at(90).weeksAbove, at(100).weeksAbove], [4, 2, 1]);
    assert.equal(at(90).windowsPercent, 75);
    assert.equal(at(90).limitCount, 2);
    assert.equal(at(90).waitMinutes, 155);
    assert.equal(summarise(account({ hasFiveHour: false }), 90).windowCount, 0);
});

test('lists the weeks newest first with their windows', () => {
    const rows = weekRows(account(), 90);
    assert.equal(rows[0].week.isCurrent, true);
    assert.equal(rows.reduce((sum, row) => sum + row.windowCount, 0), 4);
    assert.match(rows[0].range, /^\w{3} \d+ to \w{3} \d+$/);
});

test('draws five weekly columns that mark the ones above the threshold', () => {
    const peaks = miniPeaks(account().weeks, 90);
    assert.deepEqual(peaks.bars.map((bar) => bar.isHigh), [false, true, false, true, false]);
    assert.equal(peaks.bars[4].isCurrent, true);
    assert.equal(peaks.thresholdY, 4);
    assert.match(peaks.label, /88%, 100%, 72%, 96%, 81% so far$/);
});

test('reports how much history exists', () => {
    assert.equal(historyProgress(null, 35, now), null);
    assert.equal(historyProgress(iso(-12 * 1440), 35, now).daysRecorded, 13);
    assert.equal(historyProgress(iso(-12 * 1440), 35, now).isFilling, true);
    assert.equal(historyProgress(iso(-40 * 1440), 35, now).isFilling, false);
});

test('builds the chart of an account with a 5-hour limit', () => {
    const model = chartModel(account(), 90, now, WIDE_LAYOUT);
    assert.equal(model.viewBox, '0 0 1000 352');
    assert.equal(model.columns.length, 4);
    assert.deepEqual(model.columns.map((column) => column.isHigh), [true, true, false, true]);
    assert.equal(model.snaps.length, 4);
    assert.equal(model.projection.endY, 28);
    assert.equal(model.labels.at(-1).text, 'Now');
    assert.ok(model.nowX > 40 && model.nowX < 948);
    assert.match(model.snaps[1].tooltip.limit, /^5-hour limit reached\. Work waited 35 min\.$/);
    assert.deepEqual(model.snaps[1].tooltip.rows.map((row) => row.label), ['5-hour peak', 'Weekly use after it']);
});

test('builds a weekly-only chart that snaps to the weekly readings', () => {
    const model = chartModel(account({ hasFiveHour: false, windows: [] }), 90, now, NARROW_LAYOUT);
    assert.equal(model.hasFiveHour, false);
    assert.equal(model.columns.length, 0);
    assert.equal(model.snaps.length, 3);
    assert.deepEqual(model.snaps[0].tooltip.rows.map((row) => row.label), ['Weekly use']);
    assert.equal(model.viewBox, '0 0 332 178');
});

test('snaps the pointer to the nearest point', () => {
    assert.equal(nearestSnap([{ x: 10 }, { x: 50 }, { x: 90 }], 60), 1);
    assert.equal(nearestSnap([], 5), -1);
});

test('gives an account without weeks no chart', () => {
    assert.equal(chartModel(account({ weeks: [] }), 90, now, WIDE_LAYOUT), null);
});

test('shows the Fable limit as a third meter, without it setting the card state', () => {
    const fable = { percent: 100, resetsAt: iso(1440 * 3), status: 'rejected', recordedAt: iso(-1), isReset: false };
    const withFable = account({ current: { ...account().current, fable } });

    assert.deepEqual(meterViews(withFable, now).map((view) => [view.key, view.label, view.atLimit]), [['five_hour', '5-hour limit', false], ['seven_day', 'Weekly limit', false], ['fable', 'Fable limit', true]]);
    assert.equal(cardState(withFable, now).chip.label, 'Near limit');
    assert.equal(cardState(withFable, now).atLimit, false);
});

test('names the end of a cover by its time, with the weekday when it is not today', () => {
    assert.equal(coverUntilText(iso(98), now), '16:30');
    assert.equal(coverUntilText('2026-12-19T01:00:00Z', now), 'Sat 01:00');
});

test('sums up an account for the cover dialog', () => {
    assert.equal(usageSummary(account(), now), '5-hour 93% · weekly 81%');
    assert.equal(usageSummary(account({ hasFiveHour: false, current: { fiveHour: null, sevenDay: null, fable: null } }), now), 'No reading yet');
});

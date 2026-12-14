import assert from 'node:assert/strict';
import { test } from 'node:test';
import { endOfDay, repeatLabel, timelineOf, weekDays } from './timeline.ts';

const local = (day, hour) => new Date(2026, 11, day, hour).toISOString();
const row = (id, createdAt, change = {}) => ({
    id, createdAt, repo: 'acme/app', sourceGroup: 'ci', outcome: 'declined', reason: 'already-on-it', taskId: 7, title: 'Audit is still failing', ...change,
});

test('folds the same decision about the same thread within a day, not across days', () => {
    const days = timelineOf([row(4, local(14, 17)), row(3, local(14, 9)), row(2, local(13, 9))]);

    assert.deepEqual(days.map((day) => day.entries.map((entry) => entry.rows.map(({ id }) => id))), [[[4, 3]], [[2]]]);
    assert.equal(repeatLabel(days[0].entries[0]), '2 times');
    assert.equal(repeatLabel(days[1].entries[0]), null);
});

test('never folds an opened thread, another thread, another reason or another repository', () => {
    const at = local(14, 9);
    const [day] = timelineOf([
        row(6, at, { outcome: 'acted' }), row(5, at, { outcome: 'acted' }), row(4, at), row(3, at, { taskId: 8 }), row(2, at, { reason: 'daily-limit-reached' }), row(1, at, { repo: 'acme/site' }),
    ]);

    assert.equal(day.entries.length, 6);
});

test('folds different CI failures and previews without a thread, but keeps each email and Sentry issue', () => {
    const at = local(14, 9);
    const [previews] = timelineOf([row(2, at, { sourceGroup: 'previews', taskId: null, title: 'A' }), row(1, at, { sourceGroup: 'previews', taskId: null, title: 'B' })]);
    const [issues] = timelineOf([row(2, at, { sourceGroup: 'sentry', taskId: null, title: 'A' }), row(1, at, { sourceGroup: 'sentry', taskId: null, title: 'B' })]);

    assert.equal(repeatLabel(previews.entries[0]), 'and 1 more');
    assert.equal(issues.entries.length, 2);
});

test('counts hours on local days and keeps the total when an hour lies before the week', () => {
    const days = weekDays([{ at: local(1, 9), acted: 1, declined: 0 }, { at: local(14, 9), acted: 2, declined: 3 }], new Date(2026, 11, 14, 18));

    assert.equal(days.length, 7);
    assert.deepEqual([days[0].acted, days[6].acted, days[6].declined], [1, 2, 3]);
});

test('ends a day at the next local midnight', () => {
    assert.equal(new Date(endOfDay(new Date(2026, 11, 14, 9))).getTime(), new Date(2026, 11, 15).getTime());
    assert.match(endOfDay(new Date(2026, 11, 14)), /T\d\d:\d\d:\d\dZ$/);
});

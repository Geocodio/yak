import assert from 'node:assert/strict';
import { test } from 'node:test';
import { endOfDay, followUpWhen, repeatLabel, sourceLinkLabel, timelineOf, weekDays } from './timeline.ts';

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

test('dates a follow-up by its clock on the day of its row, and by its day on another', () => {
    const parent = new Date(2026, 11, 11, 9).toISOString();
    const now = new Date(2026, 11, 14, 18);

    assert.match(followUpWhen(new Date(2026, 11, 11, 14, 41).toISOString(), parent, now), /^2:41\s?PM$/);
    assert.match(followUpWhen(new Date(2026, 11, 14, 13, 59).toISOString(), parent, now), /^Today 1:59\s?PM$/);
    assert.match(followUpWhen(new Date(2026, 11, 12, 8, 5).toISOString(), parent, now), /^Dec 12 8:05\s?AM$/);
    assert.match(followUpWhen(new Date(2027, 0, 2, 8, 5).toISOString(), parent, now), /^Jan 2, 2027 8:05\s?AM$/);
});

test('names the page a source link leads to', () => {
    assert.equal(sourceLinkLabel('sentry', 'https://sentry.example.com/issues/1', 'Sentry'), 'Sentry issue');
    assert.equal(sourceLinkLabel('ci', 'https://github.com/acme/app/actions/runs/7/job/9', 'GitHub Actions'), 'GitHub job');
    assert.equal(sourceLinkLabel('ci', 'https://github.com/acme/app/pull/41', 'CI'), 'Pull request');
    assert.equal(sourceLinkLabel('previews', 'https://yak.example.com/deployments/1', 'Previews'), 'Preview');
    assert.equal(sourceLinkLabel('ci', 'https://github.com/acme/app/actions/runs/7', 'GitHub Actions'), 'GitHub Actions');
    assert.equal(sourceLinkLabel('ci', 'https://drone.example.com/acme/app/42', 'CI'), 'CI');
    assert.equal(sourceLinkLabel('email', 'not a link', 'Email'), 'Email');
});

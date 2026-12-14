import assert from 'node:assert/strict';
import { test } from 'node:test';
import { clockText, halfNames, hourMark, isElsewhere, isTwelveHour, nextRuns, parseTime, runText, scheduleText, toAt, typedTime, whenText } from './schedule.ts';

const week = (daysOfWeek, at = '08:30') => ({ every: 'week', at, daysOfWeek });
const NOW = Date.parse('2027-03-10T10:20:00Z'); // A Wednesday.
const iso = (runs) => runs.map((run) => run.toISOString().slice(0, 16));
// Intl puts a narrow space before AM and PM.
const plain = (text) => text.replaceAll(' ', ' ');
const read = (text, current, hasHalves) => { const minutes = parseTime(text, current, hasHalves); return minutes === null ? null : toAt(minutes); };

test('a time is read as a person types it, on both clocks', () => {
    for (const text of ['8:30', '8.30', '830', '0830', ' 08:30 ', '8:30 am', '8:30a', '8:30 a.m.']) {
        assert.equal(read(text, 0, false), '08:30', text);
        assert.equal(read(text, 0, true), '08:30', text);
    }
    for (const text of ['20:30', '8:30 pm', '8:30P', '2030']) {
        assert.equal(read(text, 0, false), '20:30', text);
        assert.equal(read(text, 0, true), '20:30', text);
    }
    assert.equal(read('8', 0, false), '08:00');
    assert.equal(read('12 am', 0, true), '00:00');
    assert.equal(read('12p', 0, true), '12:00');
});

test('a bare time on a 12-hour clock keeps the half of the day', () => {
    assert.equal(read('8:30', 900, true), '20:30');
    assert.equal(read('12', 900, true), '12:00');
    assert.equal(read('12', 60, true), '00:00');
    assert.equal(read('8:30', 900, false), '08:30');
});

test('what is not a time is refused', () => {
    for (const text of ['', 'noon', '25:00', '8:75', '13 pm', '0 am', '8:30 xm', '12345', '8:3']) {
        assert.equal(read(text, 0, true), null, text);
    }
});

test('the clock follows the locale', () => {
    assert.equal(isTwelveHour('en-US'), true);
    assert.equal(isTwelveHour('en-GB'), false);
    assert.equal(typedTime(1230, true), '8:30');
    assert.equal(typedTime(1230, false), '20:30');
    assert.equal(plain(clockText(1230, 'en-US')), '8:30 PM');
    assert.equal(clockText(510, 'en-GB'), '08:30');
    assert.deepEqual(halfNames('en-US'), ['AM', 'PM']);
    assert.deepEqual([plain(hourMark(360, 'en-US')), hourMark(360, 'de-DE')], ['6 AM', '06']);
});

test('a schedule reads as a sentence', () => {
    assert.equal(scheduleText({ every: 'weekday', at: '08:30' }, 'en-GB'), 'Every weekday at 08:30');
    assert.equal(plain(scheduleText({ every: 'day', at: '20:30' }, 'en-US')), 'Every day at 8:30 PM');
    assert.equal(scheduleText(week([1, 2, 3, 4, 5]), 'en-GB'), 'Every weekday at 08:30');
    assert.equal(scheduleText(week([1, 4]), 'en-GB'), 'Every Monday and Thursday at 08:30');
    assert.equal(scheduleText(week([1, 3, 5]), 'en-GB'), 'Every Monday, Wednesday and Friday at 08:30');
    assert.equal(scheduleText({ every: 'week', at: '08:30', dayOfWeek: 2 }, 'en-GB'), 'Every Tuesday at 08:30');
    assert.equal(scheduleText({ every: 'month', at: '08:30', dayOfMonth: 22 }, 'en-GB'), 'On the 22nd of every month at 08:30');
    assert.equal(scheduleText({ every: 'month', at: '08:30', dayOfMonth: 12 }, 'en-GB'), 'On the 12th of every month at 08:30');
    assert.equal(scheduleText({ every: 'hour', at: '09:00' }), 'Every hour, on the hour');
    assert.equal(scheduleText({ every: 'hour', at: '09:15' }), 'Every hour, 15 minutes past');
});

test('the next runs are the ones of the server', () => {
    assert.deepEqual(iso(nextRuns(week([1, 4]), 'UTC', NOW)), ['2027-03-11T08:30', '2027-03-15T08:30', '2027-03-18T08:30']);
    assert.deepEqual(iso(nextRuns({ every: 'day', at: '08:00' }, 'Europe/Copenhagen', NOW, 1)), ['2027-03-11T07:00']);
    assert.deepEqual(iso(nextRuns({ every: 'month', at: '06:30', dayOfMonth: 5 }, 'UTC', NOW)), ['2027-04-05T06:30', '2027-05-05T06:30', '2027-06-05T06:30']);
    assert.deepEqual(iso(nextRuns({ every: 'hour', at: '00:15' }, 'UTC', NOW)), ['2027-03-10T11:15', '2027-03-10T12:15', '2027-03-10T13:15']);
    assert.deepEqual(iso(nextRuns({ every: 'hour', at: '00:15' }, 'Asia/Kolkata', NOW, 1)), ['2027-03-10T10:45']);
    // New York skips 02:00 to 03:00 on 14 March 2027, and repeats 01:00 to 02:00 on 7 November.
    assert.deepEqual(iso(nextRuns({ every: 'day', at: '02:30' }, 'America/New_York', Date.parse('2027-03-14T04:00:00Z'), 2)), ['2027-03-14T07:30', '2027-03-15T06:30']);
    assert.deepEqual(iso(nextRuns({ every: 'day', at: '01:30' }, 'America/New_York', Date.parse('2027-11-07T03:00:00Z'), 2)), ['2027-11-07T05:30', '2027-11-08T06:30']);
});

test('a run is told in the day and the clock of the viewer', () => {
    const viewer = { zone: 'Europe/Copenhagen', locale: 'en-GB' };

    assert.equal(runText(new Date('2027-03-10T22:30:00Z'), viewer, NOW), 'Today 23:30');
    assert.equal(runText(new Date('2027-03-10T23:30:00Z'), viewer, NOW), 'Tomorrow 00:30');
    assert.equal(runText(new Date('2027-03-15T08:00:00Z'), viewer, NOW), 'Monday 09:00');
    assert.match(runText(new Date('2027-04-05T08:00:00Z'), viewer, NOW), /^Mon,? 5 Apr 10:00$/);
});

test('another time zone is named only when its clock differs', () => {
    const row = (timezone, schedule = { every: 'weekday', at: '08:30' }) => ({ triggerText: null, schedule, timezone });
    const viewer = { zone: 'Europe/Copenhagen', locale: 'en-GB' };

    assert.equal(whenText(row('Europe/Copenhagen'), viewer, NOW), 'Every weekday at 08:30');
    assert.equal(whenText(row('Europe/Berlin'), viewer, NOW), 'Every weekday at 08:30');
    assert.equal(whenText(row(null), viewer, NOW), 'Every weekday at 08:30');
    assert.equal(whenText(row('America/New_York'), viewer, NOW), 'Every weekday at 08:30 in New York (14:30 for you)');
    assert.equal(whenText(row('America/New_York', { every: 'hour', at: '00:15' }), viewer, NOW), 'Every hour, 15 minutes past');
    assert.equal(whenText({ triggerText: 'When another tool calls it', schedule: null, timezone: null }, viewer, NOW), 'When another tool calls it');
    // London and Lisbon agree the whole year; London and Reykjavik only in winter.
    assert.equal(isElsewhere({ every: 'day', at: '08:30' }, 'Atlantic/Reykjavik', { zone: 'Europe/London' }, Date.parse('2027-01-10T10:00:00Z')), true);
    assert.equal(isElsewhere({ every: 'day', at: '08:30' }, 'Europe/Lisbon', { zone: 'Europe/London' }, NOW), false);
});

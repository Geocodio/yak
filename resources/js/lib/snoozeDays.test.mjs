import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isSnoozable, parseDay, snoozeChoices, snoozeDay } from './snoozeDays.ts';

// A Friday afternoon.
const now = new Date(2026, 11, 25, 14, 30);
const day = (text, from = now) => {
    const date = parseDay(text, from);

    return date === null ? null : `${date.getFullYear()}-${date.getMonth() + 1}-${date.getDate()} ${date.getHours()}`;
};

test('reads what people type as a day, at nine in the morning', () => {
    const expected = {
        tomorrow: '2026-12-26 9',
        '3 days': '2026-12-28 9',
        'in 3 days': '2026-12-28 9',
        3: '2026-12-28 9',
        '2w': '2027-1-8 9',
        'a week': '2027-1-1 9',
        '1 month': '2027-1-25 9',
        'next tuesday': '2026-12-29 9',
        'Until Tue': '2026-12-29 9',
        // Never today.
        friday: '2027-1-1 9',
        'next week': '2026-12-28 9',
        'next month': '2027-1-1 9',
        'jan 12': '2027-1-12 9',
        '12 January': '2027-1-12 9',
        'Dec 31st': '2026-12-31 9',
        'march 3, 2028': '2028-3-3 9',
        '2027-02-01': '2027-2-1 9',
    };

    for (const [text, date] of Object.entries(expected)) {
        assert.equal(day(text), date, text);
    }
});

test('finds no day in other words, or in a date that does not exist', () => {
    for (const text of ['when it rains', 'a', 'tu', 'foo 12', 'feb 30', '2027-13-01', '3 hours']) {
        assert.equal(parseDay(text, now), null, text);
    }
});

test('a month without this day ends on its last one', () => {
    assert.equal(day('1 month', new Date(2027, 0, 31, 8)), '2027-2-28 9');
});

test('today and the past are too early, and a day past five years is too far', () => {
    assert.equal(isSnoozable(parseDay('tomorrow', now), now), true);
    for (const text of ['today', 'yesterday', 'dec 25', '0 days', '6 years']) {
        assert.equal(snoozeChoices(text, now).problem, 'Pick a day after today, within five years.', text);
    }
});

test('offers the usual days by date, or the one day that was typed', () => {
    assert.deepEqual(snoozeChoices(' ', now).choices.map(({ label }) => label), ['Tomorrow', 'In 3 days', 'Next week', 'Next month', 'In 2 weeks']);
    assert.deepEqual(snoozeChoices('next tuesday', now).choices.map(({ label }) => label), ['Tuesday']);
    assert.match(snoozeChoices('when it rains', now).problem, /No day in that/);
});

test('names the year only for a day that could be taken for a nearer one', () => {
    assert.equal(snoozeDay(parseDay('jan 12', now), now), 'Tue, Jan 12');
    assert.equal(snoozeDay(parseDay('march 3 2028', now), now), 'Fri, Mar 3, 2028');
});

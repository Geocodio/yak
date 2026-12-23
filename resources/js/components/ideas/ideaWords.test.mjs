import assert from 'node:assert/strict';
import { test } from 'node:test';
import { awakeWords, dayWords, restDays, restWords, restedWords, stateWords } from './ideaWords.ts';

const now = new Date(2026, 2, 2, 9, 30);

test('next week and next month keep the day, also at the end of a month and a year', () => {
    assert.deepEqual(restDays(now), { tomorrow: '2026-03-03', nextWeek: '2026-03-09', nextMonth: '2026-04-02' });
    assert.equal(restDays(new Date(2027, 0, 31)).nextMonth, '2027-02-28');
    assert.deepEqual(restDays(new Date(2026, 11, 31, 23, 59)), { tomorrow: '2027-01-01', nextWeek: '2027-01-07', nextMonth: '2027-01-31' });
});

test('a day has its year only when that is another one', () => {
    assert.equal(dayWords('2026-12-24', now), 'December 24');
    assert.equal(dayWords('2027-03-01', now), 'March 1, 2027');
});

test('a rest says who ends it when it has no day', () => {
    assert.equal(restWords({ until: '2026-03-20', isMine: false, byName: 'Priya Shah' }, now), 'Rests until March 20');
    assert.equal(restWords({ until: null, isMine: true, byName: null }, now), 'Rests until you open it');
    assert.equal(restWords({ until: null, isMine: false, byName: 'Priya Shah' }, now), 'Rests until Priya opens it');
});

test('an idea that woke up says who asked and does not call a past day today', () => {
    const rest = { since: '2026-02-01T09:00:00Z', byName: null, isMine: true };

    assert.equal(awakeWords({ ...rest, until: '2026-03-02' }, now), 'You asked to see this again today.');
    assert.equal(awakeWords({ ...rest, until: '2026-02-27' }, now), 'You asked to see this again on February 27.');
    assert.equal(awakeWords({ ...rest, until: '2026-03-02', isMine: false, byName: 'Priya Shah' }, now), 'Priya asked to see this again today.');
});

test('the length of a rest uses the largest unit that fits', () => {
    const since = (days) => new Date(now.getTime() - days * 86_400_000).toISOString();

    assert.equal(restedWords(since(0.5), now), 'Rested for less than a day');
    assert.equal(restedWords(since(1), now), 'Rested for 1 day');
    assert.equal(restedWords(since(35), now), 'Rested for 5 weeks');
    assert.equal(restedWords(since(95), now), 'Rested for 3 months');
});

test('a card has one state, and a question comes first', () => {
    const idea = { asks: null, isWorking: false, isClosed: false, state: 'growing', rest: null, touchedAt: new Date(now.getTime() - 120_000).toISOString() };
    const resting = { state: 'resting', rest: { until: '2026-03-20', since: idea.touchedAt, isMine: true, byName: null } };

    assert.equal(stateWords({ ...idea, ...resting, asks: 'Asks you', isWorking: true }, now), 'Asks you something');
    assert.equal(stateWords({ ...idea, asks: 'Asks Priya' }, now), 'Asks Priya');
    assert.equal(stateWords({ ...idea, ...resting, isWorking: true }, now), 'Yak is working');
    assert.equal(stateWords({ ...idea, ...resting }, now), 'Rests until March 20');
    assert.equal(stateWords(idea, now), '2 minutes ago');
    assert.equal(stateWords({ ...idea, isClosed: true }, now), 'Closed, 2 minutes ago');
});

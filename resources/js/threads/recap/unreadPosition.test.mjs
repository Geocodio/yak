import assert from 'node:assert/strict';
import { test } from 'node:test';
import { unreadPosition } from './unreadPosition.ts';

const event = (sequence) => ({ type: 'event', item: { sequence } });
const person = (uuid, readAfterSequence, sentAt = '2026-12-05T10:00:00Z', pending = false) => ({ type: 'person', pending, message: { uuid, sentAt, readAfterSequence } });
const since = '2026-12-05T14:55:00Z';

test('skips history messages at the top and finds the first newer event', () => {
    const entries = [person('a', null), person('b', null), event(3), event(4), event(5)];

    assert.equal(unreadPosition(entries, 4, since), 4);
});

test('an event at exactly the position is old', () => {
    assert.equal(unreadPosition([event(3), event(4)], 4, since), null);
});

test('a message anchored after the position is new before the first new event', () => {
    const entries = [event(3), event(4), person('c', 5), event(6)];

    assert.equal(unreadPosition(entries, 4, since), 2);
});

test('a message anchored at the position is old', () => {
    assert.equal(unreadPosition([event(4), person('c', 4)], 4, since), null);
});

test('reads the live anchor of a message from the read sequences', () => {
    const entries = [event(4), person('live', null), event(6)];

    assert.equal(unreadPosition(entries, 4, since, { live: 5 }), 1);
});

test('a pending message sent after the person left is new with no newer event', () => {
    const entries = [event(3), person('p', null, '2026-12-05T15:10:00Z', true)];

    assert.equal(unreadPosition(entries, 4, since), 1);
});

test('a pending message sent before the person left is old', () => {
    const entries = [event(3), person('p', null, '2026-12-05T14:00:00Z', true)];

    assert.equal(unreadPosition(entries, 4, since), null);
});

test('nothing new gives null', () => {
    assert.equal(unreadPosition([], 4, since), null);
    assert.equal(unreadPosition([event(1), person('a', null)], 4, since), null);
});

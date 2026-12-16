import assert from 'node:assert/strict';
import { test } from 'node:test';
import { latestEntryKey } from './latestEntryKey.ts';

const event = (key, sequence) => ({ type: 'event', item: { kind: 'text', key, sequence, role: 'assistant' } });
const person = (id, extra = {}) => ({ type: 'person', pending: false, message: { id, text: 'Do it', sentAt: '2026-12-12T19:00:00Z', readAfterSequence: 0, ...extra } });

test('is empty without entries', () => {
    assert.equal(latestEntryKey([]), '');
});

test('is the newest event, also when a live line that started earlier sits last', () => {
    assert.equal(latestEntryKey([event('t1', 1), event('note', 5), event('steps:a', 2)]), 'note');
    assert.equal(latestEntryKey([event('t1', 1), event('steps:a', 2)]), 'steps:a');
});

test('is the person when a message ends the conversation', () => {
    assert.equal(latestEntryKey([event('t1', 1), person('p1', { uuid: 'u1' })]), 'u1');
    assert.equal(latestEntryKey([event('t1', 1), person(7)]), '7');
});

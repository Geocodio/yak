import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createReadTracker, mergeConversation } from './mergeConversation.ts';

const person = (uuid, extra = {}) => ({ id: `m-${uuid}`, uuid, text: uuid, authorName: 'Jane', authorInitials: 'J', model: null, state: 'pending', sentAt: '2026-01-01T00:00:00Z', readAfterSequence: null, attachmentIds: [], ...extra });
const item = (sequence, extra = {}) => ({ kind: 'text', key: `i${sequence}`, sequence, role: 'assistant', text: 't', ...extra });
const items = (...sequences) => sequences.map((sequence) => item(sequence));
const order = (entries) => entries.map((entry) => (entry.type === 'person' ? entry.message.uuid + (entry.pending ? '?' : '') : entry.item.key));

test('never renders a message twice when the same uuid is replayed', () => {
    assert.deepEqual(order(mergeConversation([person('a'), person('a')], ['a', 'a', 'a'], [])), ['a']);
});

test('keeps a message read once it was read', () => {
    const track = createReadTracker();
    track(['a']);
    const afterReplay = track([]);

    assert.deepEqual(order(mergeConversation([person('a')], afterReplay, [])), ['a']);
});

test('replays the full history after reconnect without duplicates', () => {
    assert.deepEqual(order(mergeConversation([], [], items(1, 2, 3, 4, 5, 1, 2, 3, 4, 5))), ['i1', 'i2', 'i3', 'i4', 'i5']);
});

test('places a read message at readAfterSequence and a live read one after the answer', () => {
    const anchored = person('a', { state: 'read', readAfterSequence: 2 });

    assert.deepEqual(order(mergeConversation([anchored, person('b')], ['b'], items(1, 2, 3))), ['i1', 'i2', 'a', 'i3', 'b']);
});

test('places a message anchored between two items before the next item', () => {
    assert.deepEqual(order(mergeConversation([person('a', { state: 'read', readAfterSequence: 12 })], [], items(9, 15))), ['i9', 'a', 'i15']);
});

test("keeps the person's messages in send order when an earlier one was read later", () => {
    const first = person('a', { state: 'read', readAfterSequence: 3 });
    const second = person('b', { state: 'read', readAfterSequence: 1, sentAt: '2026-01-01T00:00:30Z' });

    assert.deepEqual(order(mergeConversation([first, second], [], items(1, 2, 3))), ['i1', 'a', 'b', 'i2', 'i3']);
});

test('places a live read message where Claude read it', () => {
    assert.deepEqual(order(mergeConversation([person('a')], ['a'], items(1, 2, 3), { a: 2 })), ['i1', 'i2', 'a', 'i3']);
});

test('keeps a second result in the same turn', () => {
    const results = [item(4, { kind: 'result', key: 'result:4', text: 'one' }), item(7, { kind: 'result', key: 'result:7', text: 'two' })];

    assert.deepEqual(order(mergeConversation([], [], results)), ['result:4', 'result:7']);
});

test('keeps an unread message greyed at the end', () => {
    assert.deepEqual(order(mergeConversation([person('a')], [], items(1))), ['i1', 'a?']);
});

test("shows a cancelled message where it was sent, since Claude may have acted on it", () => {
    const cancelled = person('a', { state: 'cancelled', readAfterSequence: 2 });

    assert.deepEqual(order(mergeConversation([cancelled], [], items(1, 2, 3))), ['i1', 'i2', 'a', 'i3']);
});

test('keeps a cancelled message without a place as earlier history, not greyed', () => {
    assert.deepEqual(order(mergeConversation([person('a', { state: 'cancelled' })], [], items(1))), ['a', 'i1']);
});

test('shows a read message with a live read sequence once', () => {
    assert.deepEqual(order(mergeConversation([person('a', { state: 'read' })], [], items(1, 2), { a: 1 })), ['i1', 'a', 'i2']);
});

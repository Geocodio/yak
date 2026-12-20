import assert from 'node:assert/strict';
import { test } from 'node:test';
import { initialFeed, reduceFeed, reduceHeldFeed } from './feedReducer.ts';
import { rememberFeed, startingFeed } from './feedCache.ts';

const at = '2026-11-11T00:00:00Z';
const user = (sequence) => ({ sequence, type: 'entry', createdAt: at, data: { role: 'user', kind: 'prompt', text: 'hi' } });
const apply = (feed, ...events) => reduceFeed(feed, { kind: 'events', events });
const aligned = (feed) => assert.equal(feed.entrySequences.length, feed.state.entries.length);

test('records the sequence of each appended entry', () => {
    const feed = apply(initialFeed(), user(3), user(5));

    assert.deepEqual(feed.entrySequences, [3, 5]);
    aligned(feed);
});

test('stays aligned through duplicate drops', () => {
    const feed = apply(apply(initialFeed(), user(1), user(2)), user(2), user(1), user(3));

    assert.deepEqual(feed.entrySequences, [1, 2, 3]);
    aligned(feed);
});

test('stays aligned through gap catch-up with non-entry events and latestSequence', () => {
    const delta = { sequence: 2, type: 'delta', createdAt: at, data: { blockKey: 'm:0', kind: 'text', text: 'x' } };
    const feed = reduceFeed(apply(initialFeed(), user(1)), { kind: 'events', events: [delta, user(3), user(4)], latestSequence: 9 });

    assert.deepEqual(feed.entrySequences, [1, 3, 4]);
    assert.equal(feed.state.lastSequence, 9);
    aligned(feed);
});

test('stream.reset keeps entries and sequences; reset clears both', () => {
    const reset = { sequence: 3, type: 'stream.reset', createdAt: at, data: {} };
    const feed = apply(apply(initialFeed(), user(1), user(2)), reset);

    assert.deepEqual(feed.entrySequences, [1, 2]);
    aligned(feed);

    const cleared = reduceFeed(feed, { kind: 'reset' });

    assert.deepEqual(cleared.entrySequences, []);
    aligned(cleared);
});

test('a held feed ignores actions for another thread and starts over when told', () => {
    const held = { threadId: 'a', feed: initialFeed() };
    const other = reduceHeldFeed(held, { threadId: 'b', action: { kind: 'events', events: [user(1)] } });

    assert.equal(other, held);

    const own = reduceHeldFeed(held, { threadId: 'a', action: { kind: 'events', events: [user(1)] } });
    assert.deepEqual(own.feed.entrySequences, [1]);

    const moved = reduceHeldFeed(own, { threadId: 'b', start: initialFeed() });
    assert.equal(moved.threadId, 'b');
    assert.deepEqual(moved.feed.entrySequences, []);
});

test('a thread opened again starts from the feed this tab last kept, and only the latest few are kept', () => {
    const seen = apply(initialFeed(), user(1), user(2));

    rememberFeed('kept', seen);
    assert.equal(startingFeed('kept'), seen);
    assert.deepEqual(startingFeed('never-opened').entrySequences, []);

    for (let index = 0; index < 8; index++) {
        rememberFeed(`later-${index}`, seen);
    }

    assert.deepEqual(startingFeed('kept').entrySequences, []);
    assert.equal(startingFeed('later-0'), seen);
});

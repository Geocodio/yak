import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import { createCatchUpRunner } from './catchUpRunner.ts';
import { startingFeed } from './feedCache.ts';
import { fetchOpenThreadEvents, loadFeedAhead } from './loadFeedAhead.ts';

const PAGE = 500;
const realFetch = globalThis.fetch;
afterEach(() => {
    globalThis.fetch = realFetch;
});

/** A server that holds a thread of `total` events, and the `after` of every page it was asked for. */
function serve(total, { isHeld = false, latestSequence = total } = {}) {
    const asked = [];
    let release = () => {};
    const held = isHeld ? new Promise((resolve) => (release = resolve)) : Promise.resolve();
    globalThis.fetch = async (url) => {
        const after = Number(new URL(url, 'https://yak.test').searchParams.get('after'));
        asked.push(after);
        await held;
        const events = Array.from({ length: Math.min(PAGE, total - after) }, (_, index) => ({ sequence: after + index + 1, type: 'text', data: { text: 'x' }, createdAt: '2026-03-02T09:30:00Z' }));

        return new Response(JSON.stringify({ events, latestSequence }), { headers: { 'Content-Type': 'application/json' } });
    };

    return { asked, release };
}

/** What the open page does: it catches up from the feed it starts with. */
async function openThread(threadId) {
    const sequences = [];
    let last = startingFeed(threadId).state.lastSequence;
    await createCatchUpRunner({
        fetchAfter: (after) => fetchOpenThreadEvents(threadId, after),
        getLastSequence: () => last,
        onResult: ({ events, latestSequence }) => {
            sequences.push(...events.map((event) => event.sequence));
            last = latestSequence;
        },
        onStatus: () => {},
    }).request();

    return { sequences, last };
}

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

test('a hover loads one page of a long history, and the open page goes on from there', async () => {
    const { asked } = serve(1200);
    loadFeedAhead('long');
    await settle();
    assert.deepEqual(asked, [0]);
    assert.notEqual(startingFeed('long').state.connection, 'live');

    const { last } = await openThread('long');

    assert.deepEqual(asked, [0, 500, 1000]);
    assert.equal(last, 1200);
});

test('a short history is whole after the hover', async () => {
    serve(3);
    loadFeedAhead('short');
    await settle();

    assert.equal(startingFeed('short').state.connection, 'live');
    assert.equal(startingFeed('short').state.lastSequence, 3);
});

test('a short history is whole when the newest event is one that the server does not store', async () => {
    serve(3, { latestSequence: 4 });
    loadFeedAhead('live-only');
    await settle();

    assert.equal(startingFeed('live-only').state.connection, 'live');
    // The open page asks from the newest event it has, so an event that is only late is not skipped.
    assert.equal(startingFeed('live-only').state.lastSequence, 3);
});

test('a thread that opens while its history loads ahead does not ask for that page again', async () => {
    const { asked, release } = serve(1200, { isHeld: true });
    loadFeedAhead('early');
    loadFeedAhead('early');
    const opened = openThread('early');
    release();
    const { sequences } = await opened;

    assert.deepEqual(asked, [0, 500, 1000]);
    assert.deepEqual(sequences, Array.from({ length: 1200 }, (_, index) => index + 1));
});

test('a page that arrived from a load ahead is followed by a fresh question, for what came meanwhile', async () => {
    const { asked, release } = serve(3, { isHeld: true });
    loadFeedAhead('fresh');
    const opened = openThread('fresh');
    release();
    await opened;

    assert.deepEqual(asked, [0, 3]);
});

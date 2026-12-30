import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createCatchUpRunner } from './catchUpRunner.ts';

function setup(fetchAfter) {
    let last = 0;
    const statuses = [];
    const calls = [];
    const runner = createCatchUpRunner({
        fetchAfter: (after) => {
            calls.push(after);

            return fetchAfter(after);
        },
        getLastSequence: () => last,
        onResult: ({ latestSequence }) => {
            last = latestSequence;
        },
        onStatus: (status) => statuses.push(status),
    });

    return { runner, calls, statuses };
}

const gate = () => {
    let release;
    const promise = new Promise((resolve) => (release = resolve));

    return { promise, release };
};

test('reruns once when a gap is requested during an in-flight catch-up', async () => {
    const gates = [gate(), gate()];
    let run = 0;
    const { runner, calls, statuses } = setup(() => {
        const current = run++;

        return gates[current].promise.then(() => ({ events: [{ sequence: (current + 1) * 10 }], latestSequence: (current + 1) * 10 }));
    });

    const first = runner.request();
    runner.request();
    gates[0].release();
    await new Promise((resolve) => setImmediate(resolve));
    gates[1].release();
    await first;

    assert.deepEqual(calls, [0, 10]);
    assert.equal(statuses.at(-1), 'live');
});

test('a request with no gap during flight causes no extra run', async () => {
    const g = gate();
    const { runner, calls } = setup(() => g.promise.then(() => ({ events: [{ sequence: 5 }], latestSequence: 5 })));

    const first = runner.request();
    g.release();
    await first;
    await runner.request();

    assert.deepEqual(calls, [0, 5]);
});

test('a failed fetch goes offline and does not rerun', async () => {
    const { runner, calls, statuses } = setup(() => Promise.reject(new Error('down')));

    const first = runner.request();
    runner.request();
    await first;

    assert.equal(calls.length, 1);
    assert.equal(statuses.at(-1), 'offline');
});

test('polls over HTTP until caught up, after a failure, and while the socket is not connected', async () => {
    const { needsHttpCatchUp } = await import('./catchUpRunner.ts');
    const healthy = { hasCaughtUp: true, lastCatchUpFailed: false, socketState: 'connected' };

    assert.equal(needsHttpCatchUp(healthy), false);
    assert.equal(needsHttpCatchUp({ ...healthy, hasCaughtUp: false }), true);
    assert.equal(needsHttpCatchUp({ ...healthy, lastCatchUpFailed: true }), true);
    assert.equal(needsHttpCatchUp({ ...healthy, socketState: 'connecting' }), true);
    assert.equal(needsHttpCatchUp({ ...healthy, socketState: 'unavailable' }), true);
});

test('tells offline from a socket that is only reconnecting', async () => {
    const { linkKind } = await import('./catchUpRunner.ts');
    const healthy = { lastCatchUpFailed: false, isBrowserOnline: true, hasSocket: true, socketDownForMs: 0 };

    assert.equal(linkKind(healthy), 'ok');
    assert.equal(linkKind({ ...healthy, socketDownForMs: 2000 }), 'ok');
    assert.equal(linkKind({ ...healthy, socketDownForMs: 6000 }), 'reconnecting');
    assert.equal(linkKind({ ...healthy, hasSocket: false, socketDownForMs: 6000 }), 'ok');
    assert.equal(linkKind({ ...healthy, lastCatchUpFailed: true, socketDownForMs: 6000 }), 'offline');
    assert.equal(linkKind({ ...healthy, isBrowserOnline: false }), 'offline');
});

test('fetches every page of a long thread before it counts as caught up', async () => {
    const stored = Array.from({ length: 1200 }, (_, index) => ({ sequence: index + 1 }));
    const calls = [];
    const reported = [];
    const runner = createCatchUpRunner({
        fetchAfter: (after) => {
            calls.push(after);

            return Promise.resolve({ events: stored.filter((event) => event.sequence > after).slice(0, 500), latestSequence: 1210 });
        },
        getLastSequence: () => 0,
        onResult: ({ latestSequence }) => reported.push(latestSequence),
        onStatus: () => {},
    });

    await runner.request();

    assert.deepEqual(calls, [0, 500, 1000, 1200]);
    // The 10 sequences past the last stored event are never fetched, so the feed stops at the newest event it holds.
    // The page draws the whole history once.
    assert.deepEqual(reported, [1200]);
});

test('keeps an event the catch-up count ran ahead of: a live event after an empty page is applied', async () => {
    let last = 0;
    const applied = [];
    const apply = (event) => {
        if (event.sequence > last) {
            applied.push(event.sequence);
            last = event.sequence;
        }
    };
    const runner = createCatchUpRunner({
        fetchAfter: (after) => Promise.resolve(after === 0 ? { events: [{ sequence: 1 }, { sequence: 2 }], latestSequence: 2 } : { events: [], latestSequence: 3 }),
        getLastSequence: () => last,
        onResult: ({ events, latestSequence }) => {
            events.forEach(apply);
            last = Math.max(last, latestSequence);
        },
        onStatus: () => {},
    });

    await runner.request();
    await runner.request();
    apply({ sequence: 3 });

    assert.deepEqual(applied, [1, 2, 3]);
});

/** A server with `total` stored events that knows `before`, and a page that never draws, so its last sequence stays 0. */
function longThread(total, { failsAt = null, failsBefore = Infinity } = {}) {
    const stored = Array.from({ length: total }, (_, index) => ({ sequence: index + 1 }));
    const seen = { calls: [], results: [], statuses: [], mostAtOnce: 0, failsAt, failsBefore };
    let open = 0;
    const runner = createCatchUpRunner({
        fetchAfter: async (after, before = Infinity) => {
            seen.calls.push(after);
            seen.mostAtOnce = Math.max(seen.mostAtOnce, ++open);
            await new Promise((resolve) => setImmediate(resolve));
            open--;

            if (seen.failsAt !== null && after >= seen.failsAt && after < seen.failsBefore && before !== Infinity) {
                throw new Error('down');
            }

            return { events: stored.filter((event) => event.sequence > after && event.sequence < before).slice(0, 500), latestSequence: total };
        },
        getLastSequence: () => 0,
        onResult: ({ events }) => seen.results.push(events.map((event) => event.sequence)),
        onStatus: (status) => seen.statuses.push(status),
    });

    return { runner, seen };
}

const upTo = (last) => Array.from({ length: last }, (_, index) => index + 1);

test('loads a long history side by side and hands it over once, in order', async () => {
    const { runner, seen } = longThread(9800);
    await runner.request();

    assert.equal(seen.mostAtOnce, 6);
    assert.deepEqual(seen.results, [upTo(9800)]);
    assert.equal(seen.statuses.at(-1), 'live');
});

test('a second look before the page has drawn does not load the history again', async () => {
    const { runner, seen } = longThread(9800);
    const first = runner.request();
    runner.request();
    await first;

    assert.equal(seen.calls.filter((after) => after === 0).length, 1);
    assert.deepEqual(seen.results.at(-1), []);
});

test('a request that fails keeps what came before it, and the next look goes on from there', async () => {
    const { runner, seen } = longThread(9800, { failsAt: 5000 });
    await runner.request();

    const kept = seen.results[0].at(-1);
    assert.equal(seen.statuses.at(-1), 'offline');
    assert.ok(kept >= 5000 && kept < 9800);
    assert.deepEqual(seen.results[0], upTo(kept));

    seen.failsAt = null;
    await runner.request();

    assert.equal(seen.statuses.at(-1), 'live');
    assert.deepEqual(seen.results.flat(), upTo(9800));
});

test('ranges that arrive after a failed one are left out, so the next look loads the missing events', async () => {
    const { runner, seen } = longThread(9800, { failsAt: 5000, failsBefore: 6000 });
    await runner.request();

    const kept = seen.results[0].at(-1);
    assert.ok(seen.calls.some((after) => after >= 6000));
    assert.ok(kept < 6000);
    assert.deepEqual(seen.results[0], upTo(kept));

    seen.failsAt = null;
    await runner.request();

    assert.deepEqual(seen.results.flat(), upTo(9800));
});

test('loads a history with more events than one function call can take as arguments', async () => {
    const { runner, seen } = longThread(150_000);
    await runner.request();

    assert.equal(seen.statuses.at(-1), 'live');
    assert.equal(seen.results.length, 1);
    assert.equal(seen.results[0].length, 150_000);
});

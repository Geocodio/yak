import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createNotesStore } from './notesStore.ts';

const note = (id, state = 'ready') => ({ id, number: id, state, sendKey: null });

function deferred() {
    let resolve;
    let reject;
    const promise = new Promise((done, fail) => ((resolve = done), (reject = fail)));

    return { promise, resolve, reject };
}

function fakeFetcher(overrides = {}) {
    const calls = [];
    const fetcher = {
        list: async (threadId) => (calls.push(['list', threadId]), { notes: [note(1)], waitingSendKeys: [] }),
        add: async (threadId, input) => (calls.push(['add', threadId, input]), note(2)),
        update: async (threadId, id, body) => (calls.push(['update', threadId, id, body]), { ...note(id), body }),
        remove: async (threadId, id) => void calls.push(['remove', threadId, id]),
        send: async (threadId, key) => void calls.push(['send', threadId, key]),
        sendNow: async (threadId, id, key) => void calls.push(['sendNow', threadId, id, key]),
        restore: async (threadId, id) => (calls.push(['restore', threadId, id]), note(id)),
        ...overrides,
    };

    return { calls, fetcher };
}

test('loads the notes of a thread and tells subscribers', async () => {
    const { fetcher } = fakeFetcher();
    const store = createNotesStore(fetcher);
    let heard = 0;
    store.subscribe(() => heard++);

    const loading = store.load('t1');
    assert.equal(store.getSnapshot().isLoading, true);
    await loading;

    assert.equal(store.getSnapshot().threadId, 't1');
    assert.deepEqual(store.getSnapshot().notes.map((entry) => entry.id), [1]);
    assert.equal(store.getSnapshot().isLoading, false);
    assert.ok(heard >= 2);
});

test('drops the earlier thread notes when another thread loads', async () => {
    const { fetcher } = fakeFetcher();
    const store = createNotesStore(fetcher);
    await store.load('t1');

    const loading = store.load('t2');
    assert.equal(store.getSnapshot().threadId, 't2');
    assert.deepEqual(store.getSnapshot().notes, []);
    await loading;
});

test('ignores the answer of a thread that is no longer shown', async () => {
    const slow = deferred();
    const { fetcher } = fakeFetcher({ list: (threadId) => (threadId === 't1' ? slow.promise : Promise.resolve({ notes: [note(9)], waitingSendKeys: [] })) });
    const store = createNotesStore(fetcher);

    const first = store.load('t1');
    await store.load('t2');
    slow.resolve({ notes: [note(1)], waitingSendKeys: [] });
    await first;

    assert.equal(store.getSnapshot().threadId, 't2');
    assert.deepEqual(store.getSnapshot().notes.map((entry) => entry.id), [9]);
});

test('keeps the notes and says what failed when a load fails', async () => {
    let fail = false;
    const { fetcher } = fakeFetcher({ list: async () => { if (fail) { throw new Error('boom'); } return { notes: [note(1)], waitingSendKeys: [] }; } });
    const store = createNotesStore(fetcher);
    await store.load('t1');
    fail = true;
    await store.load('t1');

    assert.equal(store.getSnapshot().error, 'boom');
    assert.equal(store.getSnapshot().notes.length, 1);
});

test('adds, updates and removes in place', async () => {
    const { fetcher } = fakeFetcher();
    const store = createNotesStore(fetcher);
    await store.load('t1');

    const added = await store.add('t1', { body: 'x' });
    assert.equal(added.id, 2);
    assert.deepEqual(store.getSnapshot().notes.map((entry) => entry.id), [1, 2]);

    await store.update('t1', 2, 'new body');
    assert.equal(store.getSnapshot().notes[1].body, 'new body');

    await store.remove('t1', 1);
    assert.deepEqual(store.getSnapshot().notes.map((entry) => entry.id), [2]);
});

test('a refused add rejects and changes nothing', async () => {
    const { fetcher } = fakeFetcher({ add: async () => { throw new Error('This thread is closed.'); } });
    const store = createNotesStore(fetcher);
    await store.load('t1');

    await assert.rejects(store.add('t1', { body: 'x' }), /closed/);
    assert.equal(store.getSnapshot().notes.length, 1);
});

test('sending reloads the notes', async () => {
    const { fetcher, calls } = fakeFetcher();
    const store = createNotesStore(fetcher);
    await store.load('t1');
    await store.send('t1', 'key-1');

    assert.deepEqual(calls.filter((call) => call[0] !== 'list'), [['send', 't1', 'key-1']]);
    assert.equal(calls.filter((call) => call[0] === 'list').length, 2);
});

test('sends one note now and reads the list again, so the others stay on it', async () => {
    const { calls, fetcher } = fakeFetcher({ list: async () => ({ notes: [note(1), { ...note(2), state: 'sent' }], waitingSendKeys: [] }) });
    const store = createNotesStore(fetcher);
    await store.load('t1');
    const added = await store.add('t1', { body: 'Now' });

    await store.sendNow('t1', added.id, 'key-1');

    assert.deepEqual(calls.at(-1), ['sendNow', 't1', 2, 'key-1']);
    assert.deepEqual(store.getSnapshot().notes.map(({ id, state }) => [id, state]), [[1, 'ready'], [2, 'sent']]);
});

test('a note that could not be sent now stays on the list', async () => {
    const { fetcher } = fakeFetcher({ sendNow: async () => Promise.reject(new Error('This thread is closed.')) });
    const store = createNotesStore(fetcher);
    await store.load('t1');
    const added = await store.add('t1', { body: 'Now' });

    await assert.rejects(store.sendNow('t1', added.id, 'key-1'), /closed/);
    assert.deepEqual(store.getSnapshot().notes.map(({ id, state }) => [id, state]), [[1, 'ready'], [2, 'ready']]);
});

function fakeTimers() {
    const queued = new Map();
    let next = 0;

    return {
        timers: { setTimeout: (callback) => (queued.set(++next, callback), next), clearTimeout: (handle) => queued.delete(handle) },
        runAll: () => [...queued.entries()].forEach(([handle, callback]) => (queued.delete(handle), callback())),
        count: () => queued.size,
    };
}

test('a removed note leaves the list and is deleted at once, and Undo is offered until the undo time is over', async () => {
    const { calls, fetcher } = fakeFetcher();
    const clock = fakeTimers();
    const store = createNotesStore(fetcher, clock.timers);
    await store.load('t1');

    await store.removeWithUndo('t1', 1);
    assert.deepEqual(store.getSnapshot().notes, []);
    assert.deepEqual(calls.at(-1), ['remove', 't1', 1]);
    assert.deepEqual(store.getSnapshot().removed.map((entry) => entry.id), [1]);

    clock.runAll();
    assert.deepEqual(store.getSnapshot().removed, []);
});

test('undo puts back the note as the server restored it', async () => {
    const { calls, fetcher } = fakeFetcher({ restore: async (threadId, id) => (calls.push(['restore', threadId, id]), { ...note(id), state: 'sent' }) });
    const clock = fakeTimers();
    const store = createNotesStore(fetcher, clock.timers);
    await store.load('t1');

    await store.removeWithUndo('t1', 1);
    await store.undoRemove('t1', 1);

    assert.deepEqual(calls.at(-1), ['restore', 't1', 1]);
    assert.deepEqual(store.getSnapshot().notes.map((entry) => [entry.id, entry.state]), [[1, 'sent']]);
    assert.deepEqual(store.getSnapshot().removed, []);
    assert.equal(clock.count(), 0);
});

test('a failed undo keeps the note offered for another try', async () => {
    const { fetcher } = fakeFetcher({ restore: async () => { throw new Error('No'); } });
    const clock = fakeTimers();
    const store = createNotesStore(fetcher, clock.timers);
    await store.load('t1');
    await store.removeWithUndo('t1', 1);

    await assert.rejects(store.undoRemove('t1', 1), /No/);
    assert.deepEqual(store.getSnapshot().removed.map((entry) => entry.id), [1]);
    assert.equal(clock.count(), 1);
});

test('a failed delete brings the note back and is thrown', async () => {
    const { fetcher } = fakeFetcher({ remove: async () => { throw new Error('No'); } });
    const store = createNotesStore(fetcher, fakeTimers().timers);
    await store.load('t1');

    await assert.rejects(store.removeWithUndo('t1', 1), /No/);
    assert.deepEqual(store.getSnapshot().notes.map((entry) => entry.id), [1]);
    assert.deepEqual(store.getSnapshot().removed, []);
});

test('another thread drops the undo of the last one', async () => {
    const { fetcher } = fakeFetcher();
    const clock = fakeTimers();
    const store = createNotesStore(fetcher, clock.timers);
    await store.load('t1');
    await store.removeWithUndo('t1', 1);

    await store.load('t2');

    assert.deepEqual(store.getSnapshot().removed, []);
    assert.equal(clock.count(), 0);
});

test('names a set as answered only when it was still sent before, until it is forgotten', async () => {
    let notes = [{ ...note(1, 'done'), sendKey: 'old' }, { ...note(2, 'sent'), sendKey: 'new' }, { ...note(3, 'sent'), sendKey: 'new' }];
    const { fetcher } = fakeFetcher({ list: async () => ({ notes, waitingSendKeys: [] }) });
    const store = createNotesStore(fetcher);
    const answerNext = async (id) => {
        notes = notes.map((entry) => (entry.id === id ? { ...entry, state: 'done' } : entry));
        await store.load('t1');

        return store.getSnapshot().answeredSendKey;
    };

    await store.load('t1');
    assert.equal(store.getSnapshot().answeredSendKey, null);
    assert.equal(await answerNext(2), null);
    assert.equal(await answerNext(3), 'new');

    await store.load('t1');
    assert.equal(store.getSnapshot().answeredSendKey, 'new');
    store.forgetAnswered();
    await store.load('t1');
    assert.equal(store.getSnapshot().answeredSendKey, null);
});

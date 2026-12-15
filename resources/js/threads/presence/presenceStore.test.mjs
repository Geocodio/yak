import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createThreadPresence } from './presenceStore.ts';

const v = (id, colour = null) => ({ id, name: `P${id} Example`, firstName: `P${id}`, initials: 'PE', avatarUrl: null, colour });
const ids = (store) => store.getSnapshot().members.map((member) => member.id);

function fakeJoin() {
    const calls = { joined: [], left: [], whispers: [] };
    const channels = [];
    const joinChannel = (name) => {
        const handlers = { whispers: {} };
        const channel = {
            here: (callback) => ((handlers.here = callback), channel),
            joining: (callback) => ((handlers.joining = callback), channel),
            leaving: (callback) => ((handlers.leaving = callback), channel),
            whisper: (event, payload) => (calls.whispers.push({ event, payload }), channel),
            listenForWhisper: (event, callback) => ((handlers.whispers[event] = callback), channel),
        };
        calls.joined.push(name);
        channels.push(handlers);

        return { channel, leave: () => calls.left.push(name) };
    };

    return { calls, channels, joinChannel };
}

test('does nothing without a channel', () => {
    const store = createThreadPresence(() => null);

    store.join('abc');

    assert.deepEqual(store.getSnapshot().members, []);
    assert.equal(store.send('typing', { mode: 'ask' }, 1), false);
});

test('keeps the members in join order with resolved colours', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    store.join('abc');
    fake.channels[0].here([v(1, 1), v(7)]);
    fake.channels[0].joining(v(3));

    assert.deepEqual(ids(store), [1, 7, 3]);
    assert.deepEqual(store.getSnapshot().members.map((member) => member.colour), [1, 2, 3]);
});

test('leaving one of my tabs keeps me', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    store.join('abc');
    fake.channels[0].here([v(1), v(2)]);
    fake.channels[0].joining(v(1));

    assert.deepEqual(ids(store), [1, 2]);
});

test('a leave removes the person', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    store.join('abc');
    fake.channels[0].here([v(1), v(2)]);
    fake.channels[0].leaving(v(2));

    assert.deepEqual(ids(store), [1]);
});

test('joining another thread forgets the first', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    store.join('a');
    fake.channels[0].here([v(1), v(2)]);
    store.join('b');

    assert.deepEqual(fake.calls.left, ['thread-presence.a']);
    assert.deepEqual(store.getSnapshot(), { threadId: 'b', members: [] });
});

test('the returned function leaves and resets', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    const leave = store.join('a');
    leave();

    assert.deepEqual(fake.calls.left, ['thread-presence.a']);
    assert.deepEqual(store.getSnapshot(), { threadId: null, members: [] });
});

test('a stale leave does not reset the thread joined since', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    const leaveA = store.join('a');
    store.join('b');
    leaveA();

    assert.equal(store.getSnapshot().threadId, 'b');
});

test('sends nothing while I am alone', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    store.join('abc');
    fake.channels[0].here([v(1)]);

    assert.equal(store.send('typing', { mode: 'ask' }, 1), false);
    assert.equal(fake.calls.whispers.length, 0);
});

test('sends while someone else is here', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    store.join('abc');
    fake.channels[0].here([v(1), v(2)]);

    assert.equal(store.send('typing', { mode: 'ask' }, 1), true);
    assert.deepEqual(fake.calls.whispers, [{ event: 'typing', payload: { mode: 'ask' } }]);
});

test('ignores a client event from someone not present', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    const received = [];
    store.on('typing', (payload, senderId) => received.push([payload, senderId]));
    store.join('abc');
    fake.channels[0].here([v(1), v(2)]);
    fake.channels[0].whispers.typing({ mode: 'ask' }, { user_id: '99' });

    assert.deepEqual(received, []);
});

test('passes the socket\'s sender id, for handlers registered before or after join', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    const received = [];
    store.on('typing', (payload, senderId) => received.push(['before', senderId]));
    store.join('abc');
    store.on('typing', (payload, senderId) => received.push(['after', senderId]));
    fake.channels[0].here([v(1), v(2)]);
    fake.channels[0].whispers.typing({ mode: 'ask' }, { user_id: '2' });

    assert.deepEqual(received, [['before', 2], ['after', 2]]);
});

test('the snapshot object is stable until something changes', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    store.join('abc');
    const first = store.getSnapshot();

    assert.equal(store.getSnapshot(), first);
    fake.channels[0].here([v(1)]);
    assert.notEqual(store.getSnapshot(), first);
});

test('known people recolour the members and notify listeners', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    let notified = 0;
    store.subscribe(() => notified++);
    store.join('abc');
    fake.channels[0].here([v(1, 1), v(2)]);
    const before = notified;
    store.setKnownPeople([v(2, 4)]);

    assert.equal(store.getSnapshot().members[1].colour, 4);
    assert.ok(notified > before);
});

test('forgets everyone when the socket is down and fills again on here', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    store.join('abc');
    fake.channels[0].here([v(1), v(2)]);

    store.forgetMembers();

    assert.deepEqual(store.getSnapshot(), { threadId: 'abc', members: [] });
    assert.equal(store.send('typing', { mode: 'ask' }, 1), false);

    fake.channels[0].here([v(1), v(3)]);

    assert.deepEqual(ids(store), [1, 3]);
});

test('leaves while away and joins again with the whisper handlers once back', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    const seen = [];
    store.on('typing', (payload) => seen.push(payload));
    store.join('a');
    fake.channels[0].here([v(1), v(2)]);

    store.setAway(true);
    assert.deepEqual(fake.calls.left, ['thread-presence.a']);
    assert.deepEqual(ids(store), []);
    assert.equal(store.getSnapshot().threadId, 'a');

    store.setAway(false);
    assert.deepEqual(fake.calls.joined, ['thread-presence.a', 'thread-presence.a']);
    fake.channels[1].here([v(1), v(2)]);
    fake.channels[1].whispers.typing({ x: 1 }, { user_id: 2 });
    assert.deepEqual(seen, [{ x: 1 }]);
    assert.deepEqual(ids(store), [1, 2]);
});

test('a thread opened while away joins when the page is back, and leaving while away joins nothing', () => {
    const fake = fakeJoin();
    const store = createThreadPresence(fake.joinChannel);
    store.setAway(true);
    const leave = store.join('a');
    assert.deepEqual(fake.calls.joined, []);

    store.setAway(false);
    assert.deepEqual(fake.calls.joined, ['thread-presence.a']);

    leave();
    store.setAway(true);
    store.setAway(false);
    assert.equal(fake.calls.joined.length, 1);
});

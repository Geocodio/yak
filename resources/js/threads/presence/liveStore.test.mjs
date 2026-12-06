import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createLiveLayer } from './liveStore.ts';

const v = (id, name) => ({ id, name, firstName: name.split(' ')[0], initials: 'XX', avatarUrl: null, colour: null });
const priya = v(1, 'Priya Nair');
const jonas = v(2, 'Jonas Lund');
const sam = v(3, 'Sam Example');
const anchor = { id: 'abc', selector: '[data-yak-id="abc"]', tag: 'button', text: 'Add deal', path: null };
const board = { target: 'file:board', path: null };
const jonasAt = (target = 'file:board', path = null) => ({ target, path, scrollY: null });

function fakePresence(members = [priya, jonas]) {
    let snapshot = { threadId: 't1', members };
    const listeners = new Set();
    const handlers = new Map();
    const asked = [];
    const sent = [];

    return {
        asked,
        sent,
        sentOf: (name) => sent.filter((entry) => entry.name === name).map((entry) => entry.payload),
        setMembers(next, threadId = snapshot.threadId) {
            snapshot = { threadId, members: next };
            listeners.forEach((listener) => listener());
        },
        subscribe(listener) {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
        getSnapshot: () => snapshot,
        send(name, payload, myId) {
            asked.push(name);
            if (!snapshot.members.some((member) => member.id !== myId)) {
                return false;
            }
            sent.push({ name, payload });

            return true;
        },
        on(name, handler) {
            handlers.set(name, handler);

            return () => handlers.delete(name);
        },
        deliver(name, payload, senderId) {
            handlers.get(name)?.(payload, senderId);
        },
    };
}

function fakeClock() {
    let now = 1_000_000;
    let counter = 0;
    const timers = new Map();

    return {
        now: () => now,
        setTimeout(fn, ms) {
            const handle = ++counter;
            timers.set(handle, { at: now + ms, fn });

            return handle;
        },
        clearTimeout: (handle) => void timers.delete(handle),
        advance(ms) {
            const end = now + ms;

            for (;;) {
                const next = [...timers.entries()].filter(([, timer]) => timer.at <= end).sort((a, b) => a[1].at - b[1].at)[0];

                if (next === undefined) {
                    break;
                }
                timers.delete(next[0]);
                now = Math.max(now, next[1].at);
                next[1].fn();
            }
            now = end;
        },
    };
}

function setup(members) {
    const presence = fakePresence(members);
    const clock = fakeClock();
    const layer = createLiveLayer(presence, clock);
    layer.setMyId(1);

    return { presence, clock, layer };
}

test('sends nothing while nobody else is present', () => {
    const { presence, clock, layer } = setup([priya]);

    layer.report(board);
    layer.sendCursor(anchor, 0.5, 0.5, 'point');
    layer.sendDraft({ kind: 'element', element: anchor }, 'Hello');
    layer.reportScroll(0.4);
    clock.advance(2000);

    assert.deepEqual(presence.sent, []);
    assert.equal(presence.asked.includes('cursor'), false);
    assert.equal(presence.asked.includes('note-draft'), false);
});

test('sends where when the spot changes and not when it repeats', () => {
    const { presence, clock, layer } = setup();

    layer.report(board);
    layer.report({ ...board });
    layer.report({ target: 'file:board', path: 'before' });
    layer.report(null);
    layer.report(null);
    clock.advance(0);
    layer.report(null);
    clock.advance(0);

    assert.deepEqual(presence.sentOf('where'), [
        { target: 'file:board', path: null, scrollY: null },
        { target: 'file:board', path: 'before', scrollY: null },
        { target: null, path: null, scrollY: null },
    ]);
});

test('resends where once when a new member appears', () => {
    const { presence, layer } = setup();

    layer.report(board);
    presence.setMembers([priya, jonas, sam, v(4, 'Elena Costa')]);
    presence.setMembers([priya, jonas, sam, v(4, 'Elena Costa')]);

    assert.equal(presence.sentOf('where').length, 2);
});

test('sends no cursor and no draft while nobody else is at my spot', () => {
    const { presence, clock, layer } = setup();

    presence.deliver('where', jonasAt('app'), 2);
    layer.report(board);
    layer.sendCursor(anchor, 0.5, 0.5, 'point');
    layer.sendDraft({ kind: 'element', element: anchor }, 'Hello');
    layer.reportScroll(0.2);
    clock.advance(2000);

    assert.deepEqual(presence.sent.map((entry) => entry.name), ['where']);
});

test('sends at most one cursor event per 66 ms and the latest position', () => {
    const { presence, clock, layer } = setup();

    presence.deliver('where', jonasAt(), 2);
    layer.report(board);

    for (let index = 0; index < 60; index++) {
        layer.sendCursor(anchor, index / 100, 0.5, 'point');
        clock.advance(16);
    }
    clock.advance(200);

    const cursors = presence.sentOf('cursor');

    assert.ok(cursors.length <= 16, `sent ${cursors.length}`);
    assert.ok(cursors.length >= 10);
    assert.equal(cursors[cursors.length - 1].x, 0.59);
    assert.deepEqual(cursors[0].anchor, anchor);
    assert.equal(cursors[0].target, 'file:board');
});

test('sends one null cursor when the pointer is hidden and none after', () => {
    const { presence, clock, layer } = setup();

    presence.deliver('where', jonasAt(), 2);
    layer.report(board);
    layer.sendCursor(anchor, 0.5, 0.5, 'point');
    clock.advance(100);
    layer.setPointerVisible(false);
    layer.setPointerVisible(false);
    layer.hideCursor();
    layer.sendCursor(anchor, 0.6, 0.5, 'point');
    clock.advance(500);

    const cursors = presence.sentOf('cursor');

    assert.equal(cursors.length, 2);
    assert.equal(cursors[1].anchor, null);
    assert.equal(layer.isPointerVisible(), false);
});

test('ends a draft at once with null and drops a pending throttled send', () => {
    const { presence, clock, layer } = setup();
    const draftAnchor = { kind: 'element', element: anchor };

    presence.deliver('where', jonasAt(), 2);
    layer.report(board);
    layer.sendDraft(draftAnchor, 'Hel');
    layer.sendDraft(draftAnchor, 'Hello');
    layer.endDraft();
    layer.endDraft();
    clock.advance(1000);

    assert.deepEqual(presence.sentOf('note-draft').map((payload) => payload.text), ['Hel', null]);
});

test('cuts draft text to 1000 characters', () => {
    const { presence, layer } = setup();

    presence.deliver('where', jonasAt(), 2);
    layer.report(board);
    layer.sendDraft({ kind: 'element', element: anchor }, '𝔘'.repeat(1500));

    assert.equal(Array.from(presence.sentOf('note-draft')[0].text).length, 1000);
});

test('forgets a person who leaves and everything they sent', () => {
    const { presence, layer } = setup();

    presence.deliver('where', jonasAt(), 2);
    presence.deliver('cursor', { ...jonasAt(), anchor, x: 0.2, y: 0.2, mode: 'point' }, 2);
    presence.deliver('note-draft', { ...jonasAt(), anchor: { kind: 'element', element: anchor }, text: 'Hi' }, 2);

    const before = layer.getSnapshot().state;

    assert.deepEqual([Object.keys(before.where), Object.keys(before.cursors), Object.keys(before.drafts)], [['2'], ['2'], ['2']]);

    presence.setMembers([priya]);

    const after = layer.getSnapshot().state;

    assert.deepEqual([Object.keys(after.where), Object.keys(after.cursors), Object.keys(after.drafts)], [[], [], []]);
});

test('reads nothing from a payload that breaks a cap', () => {
    const { presence, layer } = setup();

    presence.deliver('where', { target: 'nowhere', path: null, scrollY: null }, 2);
    presence.deliver('cursor', { ...jonasAt(), anchor, x: 2, y: 0, mode: 'point' }, 2);

    assert.deepEqual(layer.getSnapshot().state, { where: {}, cursors: {}, drafts: {} });
});

test('empties the state when the page joins another thread', () => {
    const { presence, layer } = setup();

    presence.deliver('where', jonasAt(), 2);
    presence.setMembers([priya, jonas], 't2');

    assert.deepEqual(layer.getSnapshot().state.where, {});
    assert.equal(layer.getSnapshot().threadId, 't2');
});

test('forgets everyone when presence forgets its members', () => {
    const { presence, layer } = setup();

    presence.deliver('where', jonasAt(), 2);
    presence.setMembers([]);

    assert.deepEqual(layer.getSnapshot().state.where, {});
});

test('moves the idle clock only while a cursor is in the state', () => {
    const { presence, clock, layer } = setup();
    let notified = 0;

    layer.subscribe(() => notified++);
    clock.advance(5000);
    assert.equal(notified, 0);

    presence.deliver('cursor', { ...jonasAt(), anchor, x: 0.2, y: 0.2, mode: 'point' }, 2);
    const first = layer.getSnapshot().now;
    clock.advance(3000);

    assert.ok(layer.getSnapshot().now >= first + 2000);
});

test('sends one where with the new spot when a spot is swapped for another in the same task', () => {
    const { presence, clock, layer } = setup();

    layer.report(board);
    layer.report(null);
    layer.report({ target: 'app', path: '/deals' });
    clock.advance(0);

    assert.deepEqual(presence.sentOf('where'), [
        { target: 'file:board', path: null, scrollY: null },
        { target: 'app', path: '/deals', scrollY: null },
    ]);
});

test('still sends null when a spot ends and no other follows', () => {
    const { presence, clock, layer } = setup();

    layer.report(board);
    layer.report(null);
    clock.advance(0);

    assert.deepEqual(presence.sentOf('where').at(-1), { target: null, path: null, scrollY: null });
    assert.equal(layer.getSnapshot().mine, null);
});

test('stops the idle clock once no cursor is live', () => {
    const { presence, clock, layer } = setup();
    let notified = 0;

    layer.subscribe(() => notified++);
    presence.deliver('where', jonasAt(), 2);
    presence.deliver('cursor', { ...jonasAt(), anchor, x: 0.2, y: 0.2, mode: 'point' }, 2);
    clock.advance(62_000);

    assert.deepEqual(layer.getSnapshot().state.cursors, {});
    const afterGone = notified;
    clock.advance(600_000);

    assert.equal(notified, afterGone);
});

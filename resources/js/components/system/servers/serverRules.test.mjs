import assert from 'node:assert/strict';
import { test } from 'node:test';
import { awakeGroupLabel, cardMessage, copyWhen, drainParts, drainQuestion, failedNote, fullestParts, listLine, meterTone, shortList, stateBadge } from './serverRules.ts';

const now = Date.parse('2026-03-02T09:30:00+00:00');
const copy = (id, state, hour) => ({ id, state, at: `2026-03-02T${String(hour).padStart(2, '0')}:00:00+00:00` });
const server = (values) => ({ state: 'active', awake: 1, name: 'local', awakeCap: 2, reviews: 0, templates: null, problem: null, problemCount: 0, unreachableSince: null, ...values });

test('meters warn from 75% and fail over 90%', () => {
    assert.deepEqual([74, 75, 90, 91].map(meterTone), ['bg-ok', 'bg-warn', 'bg-warn', 'bg-fail']);
});

test('the badge counts the problems the server sends', () => {
    assert.equal(stateBadge({ state: 'problem', problemCount: 2 }).label, 'Active, 2 problems');
    assert.equal(stateBadge({ state: 'problem', problemCount: 1 }).label, 'Active, 1 problem');
});

test('a long list keeps what needs attention and the newest ready copies, in order', () => {
    const copies = [copy(1, 'failed', 1), ...Array.from({ length: 10 }, (_, index) => copy(index + 2, 'ready', index))];

    assert.deepEqual(shortList(copies).shown.map(({ id }) => id), [1, 5, 6, 7, 8, 9, 10, 11]);
    assert.equal(shortList(copies.slice(0, 8)).shown.length, 8);
});

test('a long list caps the waiting copies, keeps every failed and copying one, and keeps one that was tried', () => {
    const copies = [copy(1, 'failed', 1), copy(2, 'copying', 9), ...Array.from({ length: 20 }, (_, index) => copy(index + 3, 'pending', 1)), copy(23, 'ready', 2), copy(24, 'ready', 3)];
    const { shown, waiting } = shortList(copies);

    assert.deepEqual(shown.map(({ id }) => id), [1, 2, 3, 4, 5, 6, 23, 24]);
    assert.equal(waiting, 16);
    assert.ok(shortList(copies, new Set([22])).shown.some(({ id }) => id === 22));
});

test('the line of a server says what its state means', () => {
    assert.equal(listLine(server({})), '1 of 2 sandboxes awake');
    assert.deepEqual(
        [0, 1, 3].map((reviews) => listLine(server({ name: 'runner-1', reviews }))),
        ['1 of 2 sandboxes awake, no Yak checks running', '1 of 2 sandboxes awake, 1 Yak check running', '1 of 2 sandboxes awake, 3 Yak checks running'],
    );
    assert.equal(listLine(server({ state: 'preparing', templates: { ready: 0, total: 0 } })), 'There are no templates yet.');
    assert.equal(listLine(server({ state: 'preparing', templates: { ready: 1, total: 3 } })), '1 of 3 templates are ready');
    assert.equal(listLine(server({ state: 'unreachable' })), 'No answer');
    assert.match(listLine(server({ state: 'unreachable', unreachableSince: '2026-03-02T09:03:00+00:00' }), new Date(now)), /^No answer since .*03/);
});

test('the card speaks of charts only when there are charts, and hides a problem that the list shows', () => {
    assert.equal(cardMessage(server({ state: 'unreachable' }), false, true), 'No answer. Yak tries again every few seconds.');
    assert.equal(cardMessage(server({ state: 'unreachable' }), true, true), 'No answer. The charts and the log stop there. Yak tries again every few seconds.');
    assert.equal(cardMessage(server({ state: 'problem', problem: '1 template copy failed' }), true, false), null);
});

test('a copy says since when, and a failed one when it is tried again', () => {
    assert.equal(copyWhen({ state: 'copying', at: '2026-03-02T09:29:20+00:00' }, now), 'Copying for 40 s');
    assert.equal(copyWhen({ state: 'copying', at: '2026-03-02T09:27:00+00:00' }, now), 'Copying for 3 min');
    assert.equal(copyWhen({ state: 'ready', at: '2026-03-02T06:30:00+00:00' }, now), '3h ago');
    assert.match(failedNote({ attempts: 3, nextTryAt: '2026-03-02T10:20:00+00:00' }, { state: 'problem' }, now), /^Tried 3 times\. Yak tries again at .*20/);
    assert.equal(failedNote({ attempts: 1, nextTryAt: '2026-03-02T09:00:00+00:00' }, { state: 'problem' }, now), 'Tried 1 time. Yak tries again soon.');
    assert.equal(failedNote({ attempts: 0, nextTryAt: null }, { state: 'unreachable' }, now), 'Yak tries again when it is back.');
});

test('a drain has its own badge and line', () => {
    assert.deepEqual(['draining', 'empty'].map((state) => stateBadge({ state, problemCount: 0 }).label), ['Draining', 'Empty']);
    assert.equal(listLine(server({ state: 'draining', name: 'runner-1', reviews: 1 })), '1 of 2 sandboxes awake, 1 Yak check running');
    assert.equal(listLine(server({ state: 'empty' })), 'No sandboxes are left. You can restart or remove it.');
});

test('the question before a drain counts the sandboxes', () => {
    assert.match(drainQuestion(5), /work of 5 sandboxes and deletes them\. Each thread gets/);
    assert.match(drainQuestion(1), /work of 1 sandbox and deletes it\. Its thread gets/);
    assert.equal(drainQuestion(0), 'Running turns and Yak checks finish first. There are no sandboxes to save here now.');
});

test('a drain says what it waits for, and nothing that is zero', () => {
    assert.deepEqual(drainParts({ working: 2, reviews: 1, idle: 5, held: [] }), ['2 turns still run', '1 Yak check still runs', 'Yak saves and deletes 5 idle sandboxes']);
    assert.deepEqual(drainParts({ working: 1, reviews: 2, idle: 1, held: [] }), ['1 turn still runs', '2 Yak checks still run', 'Yak saves and deletes 1 idle sandbox']);
    assert.deepEqual(drainParts({ working: 0, reviews: 0, idle: 0, held: [] }), []);
});

test('the heading of a server on the awake card says when it takes no threads', () => {
    assert.equal(awakeGroupLabel({ name: 'local', takesThreads: true, reviews: 0 }), 'Main server');
    assert.equal(awakeGroupLabel({ name: 'runner-1', takesThreads: true, reviews: 1 }), 'runner-1 · 1 Yak check');
    assert.equal(awakeGroupLabel({ name: 'runner-2', takesThreads: false, reviews: 0 }), 'runner-2 · takes no new threads');
});

test('the value that made a server full is the highest of its three', () => {
    assert.deepEqual(fullestParts({ awake: 6, cap: 14, cpu: 34, memory: 47, full: 47 }), { places: false, cpu: false, memory: true });
    assert.deepEqual(fullestParts({ awake: 2, cap: 3, cpu: 10, memory: 67, full: 67 }), { places: true, cpu: false, memory: true });
    assert.deepEqual(fullestParts({ awake: 1, cap: 4, cpu: null, memory: null, full: null }), { places: false, cpu: false, memory: false });
});

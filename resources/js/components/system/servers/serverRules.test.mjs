import assert from 'node:assert/strict';
import { test } from 'node:test';
import { cardMessage, copyWhen, failedNote, listLine, meterTone, shortList, stateBadge } from './serverRules.ts';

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
        ['No PR reviews running', '1 PR review running', '3 PR reviews running'],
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

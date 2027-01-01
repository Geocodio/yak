import assert from 'node:assert/strict';
import { test } from 'node:test';
import { dayOf, splitThreads, startHint, threadsToBringIn } from './threadsOfProject.ts';

const row = (id, viewerState, more = {}) => ({ id, viewerState, needsYouReason: null, status: 'running', startedAt: '2026-01-01T10:00:00Z', starter: { key: 'user:1' }, isPrivate: false, ...more });

test('what waits for the person comes first by need, and a thread that gathers dust does not wait', () => {
    const { waiting, others } = splitThreads([row('works', 'working'), row('turn', 'your_turn'), row('dusty', 'needs_you', { isDusty: true }), row('asks', 'needs_you')]);

    assert.deepEqual([waiting.map(({ id }) => id), others.map(({ id }) => id)], [['asks', 'turn'], ['dusty', 'works']]);
});

test('only open threads without a project can come in, and a private one only by its owner', () => {
    const list = {
        starred: [row('a', 'working')],
        needsYou: [row('a', 'working'), row('b', 'needs_you', { project: { id: 'p' } })],
        threads: [row('c', 'closed', { status: 'closed' }), row('d', 'working', { isPrivate: true }), row('e', 'working', { isPrivate: true, starter: { key: 'user:2' } })],
    };

    assert.deepEqual(threadsToBringIn(list, 'user:1').map(({ id }) => id), ['a', 'd']);
    assert.deepEqual(threadsToBringIn(null, null), []);
});

test('the hint names only what there is', () => {
    assert.equal(startHint(0, false, 0), 'A new thread in this project.');
    assert.equal(startHint(1, false, 0), 'The new thread gets 1 file.');
    assert.equal(startHint(4, true, 2), 'The new thread gets 4 files, the instructions and 2 decisions.');
});

test('a day is Today, a date, or a date with its year', () => {
    const now = new Date(2026, 5, 10, 12);

    assert.equal(dayOf(new Date(2026, 5, 10, 1).toISOString(), now), 'Today');
    assert.doesNotMatch(dayOf(new Date(2026, 5, 9).toISOString(), now), /2026|Today/);
    assert.match(dayOf(new Date(2025, 5, 9).toISOString(), now), /2025/);
});

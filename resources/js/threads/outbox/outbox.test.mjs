import assert from 'node:assert/strict';
import { test } from 'node:test';
import { createOutbox, SESSION_ENDED } from './outbox.ts';

const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

function harness(outcomes) {
    const posted = [];
    const kinds = [];
    const timers = [];
    let keys = 0;
    const outbox = createOutbox({
        post: async (threadId, message) => {
            posted.push(`${message.key}:${message.text}`);
            kinds.push(message.kind);

            return outcomes.shift() ?? { kind: 'sent' };
        },
        onDelivered: async () => {},
        newKey: () => `k${++keys}`,
        schedule: (callback) => timers.push(callback),
    });

    return { outbox, posted, kinds, runTimers: () => timers.splice(0).forEach((timer) => timer()) };
}

test('sends in order and empties the queue', async () => {
    const { outbox, posted } = harness([]);
    outbox.enqueue(1, 'first', null);
    outbox.enqueue(1, 'second', null);
    await settle();

    assert.deepEqual(posted, ['k1:first', 'k2:second']);
    assert.deepEqual(outbox.messages(1), []);
});

test('an unreachable server makes the message wait, then repeats it with the same key', async () => {
    const { outbox, posted, runTimers } = harness([{ kind: 'unreachable' }]);
    outbox.enqueue(1, 'hello', null);
    outbox.enqueue(1, 'behind', null);
    await settle();

    assert.deepEqual(outbox.messages(1).map((message) => message.status), ['waiting', 'queued']);

    runTimers();
    await settle();

    assert.deepEqual(posted, ['k1:hello', 'k1:hello', 'k2:behind']);
    assert.deepEqual(outbox.messages(1), []);
});

test('a refused message keeps its reason and holds the queue until it is retried', async () => {
    const { outbox, posted } = harness([{ kind: 'refused', reason: 'This thread is closed.' }]);
    outbox.enqueue(1, 'hello', null);
    outbox.enqueue(1, 'behind', null);
    await settle();

    assert.equal(outbox.messages(1)[0].status, 'refused');
    assert.equal(outbox.messages(1)[0].reason, 'This thread is closed.');
    assert.deepEqual(posted, ['k1:hello']);

    outbox.retry(1, 'k1');
    await settle();

    assert.deepEqual(posted, ['k1:hello', 'k1:hello', 'k2:behind']);
});

test('cancel returns the text and lets the next message go', async () => {
    const { outbox, posted } = harness([{ kind: 'refused', reason: 'no' }]);
    outbox.enqueue(1, 'hello', null);
    outbox.enqueue(1, 'behind', null);
    await settle();

    assert.equal(outbox.cancel(1, 'k1'), 'hello');
    await settle();

    assert.deepEqual(posted, ['k1:hello', 'k2:behind']);
    assert.deepEqual(outbox.messages(1), []);
});

test('queues of different threads do not hold each other', async () => {
    const { outbox, posted } = harness([{ kind: 'refused', reason: 'no' }]);
    outbox.enqueue(1, 'stuck', null);
    outbox.enqueue(2, 'free', null);
    await settle();

    assert.deepEqual(posted, ['k1:stuck', 'k2:free']);
    assert.deepEqual(outbox.messages(2), []);
});

test('sends a comment with its kind and keeps the kind on a retry', async () => {
    const { outbox, posted, kinds, runTimers } = harness([{ kind: 'unreachable' }]);
    outbox.enqueue(1, 'for the team', null, null, [], [], 'comment');
    outbox.enqueue(1, 'ask', null);
    await settle();

    assert.deepEqual(outbox.messages(1).map((message) => message.kind), ['comment', 'ask']);

    runTimers();
    await settle();

    assert.deepEqual(posted, ['k1:for the team', 'k1:for the team', 'k2:ask']);
    assert.deepEqual(kinds, ['comment', 'comment', 'ask']);
});

const kept = (over = {}) => ({ key: 'old', text: 'left behind', model: null, effort: null, files: [], refs: [], kind: 'ask', status: 'sending', reason: null, createdAt: '2026-01-02T10:00:00Z', ...over });

function keeping(outcomes = [], now = '2026-01-02T10:05:00Z') {
    const posted = [];
    const saves = [];
    const outbox = createOutbox({
        post: async (threadId, message) => {
            posted.push(message.key);

            return outcomes.shift() ?? { kind: 'sent' };
        },
        onDelivered: async () => {},
        newKey: () => 'new',
        now: () => Date.parse(now),
        schedule: () => {},
        save: (threadId, messages) => saves.push(messages.map((message) => `${message.key}:${message.status}`)),
    });

    return { outbox, posted, saves };
}

test('saves a message when it is added and when it is gone, not for each step of a send', async () => {
    const { outbox, saves } = keeping();
    outbox.enqueue(1, 'hello', null);
    await settle();

    assert.deepEqual(saves, [['new:queued'], []]);
});

test('saves that a message was refused', async () => {
    const { outbox, saves } = keeping([{ kind: 'refused', reason: 'This thread is closed.' }]);
    outbox.enqueue(1, 'hello', null);
    await settle();

    assert.deepEqual(saves, [['new:queued'], ['new:refused']]);
});

test('sends what an earlier page left behind, with its own key, for its own thread', async () => {
    const { outbox, posted } = keeping([{ kind: 'unreachable' }]);
    outbox.enqueue(1, 'newer', null);
    outbox.restore(2, [kept()]);
    await settle();

    assert.deepEqual(posted, ['new', 'old']);
    assert.deepEqual(outbox.messages(2), []);
});

test('does not send a restored message by itself when it is old or the server refused it', async () => {
    const old = keeping([], '2026-01-04T10:00:00Z');
    old.outbox.restore(1, [kept()]);
    const refused = keeping();
    refused.outbox.restore(1, [kept({ status: 'refused', reason: 'This thread is closed.' })]);
    await settle();

    assert.deepEqual([old.posted, refused.posted], [[], []]);
    assert.equal(old.outbox.messages(1)[0].status, 'refused');
    assert.equal(refused.outbox.messages(1)[0].reason, 'This thread is closed.');
});

test('sends a restored message that failed only because the session had ended', async () => {
    const { outbox, posted } = keeping();
    outbox.restore(1, [kept({ status: 'refused', reason: SESSION_ENDED })]);
    await settle();

    assert.deepEqual(posted, ['old']);
});

test('takes a message once when it was left behind twice', async () => {
    const { outbox, posted } = keeping([{ kind: 'unreachable' }]);
    outbox.restore(1, [kept()]);
    outbox.restore(1, [kept()]);
    await settle();

    assert.deepEqual(posted, ['old']);
    assert.equal(outbox.messages(1).length, 1);
});

test('releases a thread without a change to what is kept', () => {
    const { outbox, saves } = keeping([], '2026-01-04T10:00:00Z');
    outbox.restore(1, [kept()]);
    outbox.release(1);

    assert.deepEqual(outbox.messages(1), []);
    assert.deepEqual(saves, [['old:refused']]);
});

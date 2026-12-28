import assert from 'node:assert/strict';
import { test } from 'node:test';
import { groupQueued, latestEditable } from './queuedGroups.ts';

const row = (id, change = {}) => ({ id, mode: 'queue', sourceLabel: null, authorName: 'Jane Cooper', author: null, canEditText: true, ...change });
const ids = (messages) => groupQueued(messages).map((group) => group.messages.map(({ id }) => id));

test('neighbours from one person share a name, and the queue order stays', () => {
    assert.deepEqual(ids([row(1), row(2), row(3, { authorName: 'Priya Shah' }), row(4)]), [[1, 2], [3], [4]]);
});

test('a message from a channel, or one already on its way, stands apart', () => {
    assert.deepEqual(ids([row(1, { mode: 'steer' }), row(2), row(3, { sourceLabel: 'Slack' })]), [[1], [2], [3]]);
});

test('the newest message that the person may edit is the one the up arrow opens', () => {
    assert.equal(latestEditable([row(4), row(2), row(9, { canEditText: false })])?.id, 4);
    assert.equal(latestEditable([]), undefined);
});

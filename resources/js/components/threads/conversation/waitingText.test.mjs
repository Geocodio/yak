import assert from 'node:assert/strict';
import { test } from 'node:test';
import { rowState, waitingRows, waitingText } from './waitingText.ts';

const running = (threadId, runningSeconds, extra = {}) => ({ state: 'running', idleMinutes: null, isMine: false, isThis: false, isOfOwner: false, threadId, title: threadId, runningSeconds, ...extra });
const paused = (threadId, idleMinutes, extra = {}) => ({ ...running(threadId, null, extra), state: 'paused', idleMinutes });
const waiting = (slots, extra = {}) => ({ position: 1, turnsRunning: 0, turnsLimit: 2, accountName: 'Work', slots, ownSlotsUsed: null, ownSlotsCap: null, stoppableThreadId: null, awakeCap: slots.length, idleGraceMinutes: 10, reason: 'global_cap', ...extra });
const text = (data, place = { place: 1, total: 1, isNext: true }) => waitingText(data, 'waiting_for_sandbox', place);

test('puts the sandbox that frees first on top, then the longest running turn', () => {
    const rows = waitingRows(waiting([running('short', 60), paused('later', 2), running('unknown', null), paused('soon', 9), running('long', 7200), paused('no-activity', null)]));

    assert.deepEqual(rows.map((row) => row.threadId), ['no-activity', 'soon', 'later', 'long', 'short', 'unknown']);
    assert.deepEqual(rows.map((row) => rowState(row, 10)), ['frees now', 'frees in about 1m', 'frees in about 8m', 'running for 2h 0m', 'running for 1m', 'running']);
});

test('says the place in line and does not promise the first sandbox to a thread further back', () => {
    const data = waiting([paused('soon', 9), running('long', 60)]);

    assert.deepEqual(text(data, { place: 8, total: 8, isNext: false }), { title: '8th in line for a sandbox', detail: '8 threads wait. The first sandbox frees in about 1 minute. Your message is saved.', count: '2 of 2 sandboxes awake' });
    assert.match(text(data).detail, /^Starts in about 1 minute\./);
    assert.equal(text(data, { place: 12, total: 12, isNext: false }).title, '12th in line for a sandbox');
    assert.equal(text(data, { place: 22, total: 22, isNext: false }).title, '22nd in line for a sandbox');
    assert.equal(text(data, null).title, null);
});

test('explains a free sandbox, a busy server and low memory', () => {
    assert.match(text(waiting([], { awakeCap: 8 })).detail, /^A sandbox is free\. Starts within a minute\./);
    assert.match(text(waiting([running('long', 60)])).detail, /^Every awake sandbox is running a turn/);
    assert.match(text(waiting([paused('soon', 6)], { awakeCap: 8, reason: 'memory_floor' })).detail, /^The server is low on memory, so one sandbox must stop first\. Starts in about 4 minutes\./);
});

test('lists only the sandboxes of the owner when their share is full, and speaks to the reader', () => {
    const share = { ownSlotsUsed: 1, ownSlotsCap: 1, awakeCap: 8, reason: 'person_share' };
    const mine = waiting([running('other', 60), paused('mine', 2, { isOfOwner: true, isMine: true })], share);
    const theirs = waiting([running('my-own', 60, { isMine: true }), paused('theirs', 2, { isOfOwner: true })], share);

    assert.deepEqual(waitingRows(mine).map((row) => row.threadId), ['mine']);
    assert.match(text(mine).detail, /^You use 1 of your 1 sandboxes\. This thread starts when one of yours is idle for 10 minutes\./);
    assert.deepEqual(waitingRows(theirs).map((row) => row.threadId), ['theirs']);
    assert.match(text(theirs).detail, /^The owner of this thread uses 1 of their 1 sandboxes\./);
});

test('names the account', () => {
    const account = (extra) => waitingText(waiting([running('long', 60)], extra), 'waiting_for_account', null);

    assert.equal(account({ position: 2, turnsRunning: 2 }).title, '2nd in line for the Work account');
    assert.equal(account({ position: 2, turnsRunning: 2 }).count, '2 of 2 turns running');
    assert.equal(account({ accountName: 'the account' }).title, 'Next in line for the account');
    assert.equal(account({ position: null }).title, null);
});

test('names the number of servers only when the thread can use more than one', () => {
    const slots = [running('long', 60)];

    assert.equal(text(waiting(slots, { awakeCap: 10 })).count, '1 of 10 sandboxes awake');
    assert.equal(text(waiting(slots, { awakeCap: 24, servers: 2 })).count, '1 of 24 sandboxes awake on 2 servers');
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { channelHint, composerCopy as fullCopy } from './composerCopy.ts';

const composerCopy = (...args) => {
    const { isDefaultHint, ...copy } = fullCopy(...args);

    return copy;
};

const notice = (kind) => ({ kind });
const DEFAULT = { placeholder: 'Message Yak', hint: 'Enter to send, Shift+Enter for a new line' };

test('default copy', () => {
    assert.deepEqual(composerCopy(null, 'idle', 'none'), DEFAULT);
    assert.equal(composerCopy(notice('usage_limit'), 'idle', 'none').placeholder, 'Message Yak. It reads this after the limit resets.');
});

test('working', () => {
    assert.deepEqual(composerCopy(null, 'working', 'none'), { ...DEFAULT, placeholder: 'Add a message. Yak reads it as soon as it can.' });
});

test('restoring', () => {
    assert.deepEqual(composerCopy(notice('restoring'), 'idle', 'none'), {
        placeholder: 'Message Yak. It reads this once the sandbox is back.',
        hint: 'Enter to send. Yak reads it once the sandbox is back.',
    });
});

test('waiting for the account and for a sandbox', () => {
    assert.deepEqual(composerCopy(notice('waiting_for_account'), 'idle', 'none'), {
        placeholder: 'Message Yak. It reads this when its turn starts.',
        hint: 'Enter to send. Yak reads it when its turn starts.',
    });
    assert.equal(composerCopy(notice('waiting_for_sandbox'), 'idle', 'none').hint, 'Enter to send. Yak reads it when the sandbox is up.');
    assert.equal(composerCopy(notice('waiting_for_sandbox'), 'idle', 'none').placeholder, 'Message Yak. It reads this when the sandbox is up.');
});

test('teleport hints win', () => {
    assert.equal(composerCopy(notice('restoring'), 'idle', 'waiting').hint, 'Yak keeps working until you run the command on your computer.');
    assert.match(composerCopy(null, 'disabled_computer', 'on_device').hint, /^This thread is on /);
});

test('the channel hint says where replies land', () => {
    assert.equal(channelHint({ key: 'linear', reference: 'ENG-42' }, false), 'Replies here and in the Linear issue land in this thread.');
    assert.equal(channelHint({ key: 'github', reference: '#12' }, false), 'Replies here and /yak comments on the issue land in this thread.');
    assert.equal(channelHint({ key: 'github', reference: null }, false), null);
    assert.equal(channelHint({ key: 'slack', reference: null }, false), 'Replies here and in the Slack thread land in this thread.');
    assert.equal(channelHint({ key: 'email', reference: null }, false), 'Replies here and by email land in this thread.');
    assert.equal(channelHint({ key: 'dashboard', reference: null }, false), null);
    assert.equal(channelHint({ key: 'sentry', reference: null }, true), 'Your first message makes you the owner.');
});

test('only the plain send hint is flagged as replaceable', () => {
    assert.equal(fullCopy(null, 'idle', 'none').isDefaultHint, true);
    assert.equal(fullCopy(notice('usage_limit'), 'idle', 'none').isDefaultHint, true);
    assert.equal(fullCopy(null, 'idle', 'waiting').isDefaultHint, false);
    assert.equal(fullCopy(notice('restoring'), 'idle', 'none').isDefaultHint, false);
});

test('stopped thread says a note retries the work, with the task page wording', () => {
    assert.deepEqual(composerCopy(null, 'stopped', 'none'), { placeholder: 'Write a note for Yak…', hint: 'Send a note and Yak tries again with it.' });
});

test('stopped thread with no owner adds the owner sentence after the note sentence', () => {
    assert.equal(composerCopy(null, 'stopped', 'none', true).hint, 'Send a note and Yak tries again with it. Your first message makes you the owner.');
});

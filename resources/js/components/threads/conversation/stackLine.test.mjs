import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readableName, stackLine, stackText } from './stackLine.ts';

const message = (kind, direction, text, name = 'mobile') => ({ threadId: 'abcd1234', name, direction, kind, text, at: '2026-12-12T19:12:00Z', seconds: null });
const words = (...messages) => {
    const { tone, lead, name, rest } = stackLine(messages);

    return [tone, `${lead}${name}${rest}`];
};

test('a slug reads as a name', () => {
    assert.equal(readableName('mobile'), 'Mobile');
    assert.equal(readableName('Read the website README'), 'Read the website README');
});

test('each kind of line says who did what', () => {
    assert.deepEqual(words(message('brief', 'sent', 'Show a clear message.')), ['sent', 'Started Mobile: Show a clear message.']);
    assert.deepEqual(words(message('message', 'sent', 'Send Retry-After.')), ['sent', 'Told Mobile: Send Retry-After.']);
    assert.deepEqual(words(message('message', 'received', 'CORS is fixed.')), ['received', 'Mobile: CORS is fixed.']);
    assert.deepEqual(words(message('question', 'received', 'Which page?')), ['question', 'Mobile asks: Which page?']);
    assert.deepEqual(words(message('answer', 'sent', 'The first one.')), ['sent', 'Answered Mobile: The first one.']);
    assert.deepEqual(words(message('result', 'received', '8 files changed.')), ['received', 'Mobile reported back: 8 files changed.']);
    assert.deepEqual(words(message('failure', 'received', 'The sandbox stopped.')), ['failure', 'Mobile failed: The sandbox stopped.']);
});

test('a line between two sub-threads names both', () => {
    assert.deepEqual(words(message('message', 'received', 'To app: send Retry-After.')), ['sent', 'Mobile told App: send Retry-After.']);
    assert.deepEqual(words(message('question', 'received', 'To app: which header?')), ['question', 'Mobile asks App: which header?']);
    assert.equal(stackText(message('message', 'received', 'To app: send Retry-After.')), 'send Retry-After.');
    assert.equal(stackText(message('result', 'received', 'To docs: nothing left.')), 'To docs: nothing left.');
});

test('briefs sent together count the sub-threads', () => {
    assert.deepEqual(words(message('brief', 'sent', 'a', 'app'), message('brief', 'sent', 'b'), message('brief', 'sent', 'c', 'docs')), ['sent', 'Started 3 sub-threads: App, Mobile and Docs']);
});

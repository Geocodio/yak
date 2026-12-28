import assert from 'node:assert/strict';
import { test } from 'node:test';
import { moodOf, withGrowth, withProgress, withRead, yakLabel } from './progress.ts';

const message = (change = {}) => ({ id: 1, state: 'running', activity: null, failure: null, isAccountProblem: false, retryAt: null, question: 'Why?', answer: 'Hi 👋', isNew: false, ...change });

test('growing text keeps what came before the offset, counted in whole characters', () => {
    assert.equal(withGrowth([message()], { id: 1, offset: 4, text: ' there' }).messages[0].answer, 'Hi 👋 there');
    assert.equal(withGrowth([message()], { id: 1, offset: 0, text: 'Again' }).messages[0].answer, 'Again');
});

test('text with a gap, or of a question the page does not know, asks for a read', () => {
    assert.equal(withGrowth([message()], { id: 1, offset: 9, text: 'x' }).needsRead, true);
    assert.equal(withGrowth([], { id: 1, offset: 0, text: 'x' }).needsRead, true);
});

test('an event that comes late does not change a finished answer', () => {
    const done = message({ state: 'answered', answer: 'Done.' });
    assert.deepEqual(withGrowth([done], { id: 1, offset: 0, text: 'Do' }).messages, [done]);
    assert.deepEqual(withProgress([done], { id: 1, state: 'running', activity: 'Reading' }), { messages: [done], needsRead: false });
});

test('progress shows at once and an end is read from the server', () => {
    assert.equal(withProgress([message()], { id: 1, state: 'running', activity: 'Reading a thread' }).messages[0].activity, 'Reading a thread');
    assert.equal(withProgress([message()], { id: 1, state: 'answered' }).needsRead, true);
    assert.equal(withProgress([], { id: 7, state: 'waiting' }).needsRead, true);
});

test('a read never takes back text that arrived live', () => {
    assert.equal(withRead([message({ answer: 'Hello there' })], [message({ answer: 'Hello' })])[0].answer, 'Hello there');
    assert.equal(withRead([message({ answer: 'Let me look' })], [message({ answer: 'It is 60' })])[0].answer, 'It is 60');
    assert.equal(withRead([message({ answer: 'Hello there' })], [message({ state: 'answered', answer: 'Hi' })])[0].answer, 'Hi');
});

test('the mood of the yak follows the questions', () => {
    assert.deepEqual(moodOf([message()], []), { working: true, news: 0, bad: false });
    assert.deepEqual(moodOf([message({ state: 'answered', isNew: true }), message({ state: 'failed', isNew: true })], []), { working: false, news: 1, bad: true });
    assert.deepEqual(moodOf([message({ state: 'failed' })], [{ status: 'offline' }]), { working: false, news: 0, bad: false });
    assert.equal(yakLabel({ working: true, news: 2, bad: false }, true), 'Ask Yak. 2 new answers. Yak is working on your question');
    assert.equal(yakLabel({ working: false, news: 0, bad: false }, false), 'Ask Yak. You are offline');
});

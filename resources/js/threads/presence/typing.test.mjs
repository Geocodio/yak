import assert from 'node:assert/strict';
import { test } from 'node:test';
import { applyTyping, readTypingPayload, shouldSend, typingLabel, typists } from './typing.ts';

const v = (id, name) => ({ id, name, firstName: name.split(' ')[0], initials: 'XX', avatarUrl: null, colour: null });
const priya = v(1, 'Priya Nair');
const jonas = v(2, 'Jonas Lund');
const sam = v(3, 'Sam Example');
const ids = (people) => people.map((person) => person.id);

test('a signal makes a present teammate a typist', () => {
    const state = applyTyping({}, 2, { mode: 'ask' }, 1000);

    assert.deepEqual(ids(typists(state, [priya, jonas], 1, 1500)), [2]);
});

test('a signal goes stale after five seconds', () => {
    const state = applyTyping({}, 2, { mode: 'ask' }, 1000);

    assert.deepEqual(ids(typists(state, [priya, jonas], 1, 6000)), [2]);
    assert.deepEqual(ids(typists(state, [priya, jonas], 1, 6001)), []);
});

test('my own signal never shows to me', () => {
    const state = applyTyping({}, 1, { mode: 'ask' }, 1000);

    assert.deepEqual(typists(state, [priya, jonas], 1, 1100), []);
});

test('a person who left is not a typist', () => {
    const state = applyTyping({}, 2, { mode: 'ask' }, 1000);

    assert.deepEqual(typists(state, [priya], 1, 1100), []);
});

test('a stop signal clears at once', () => {
    const typing = applyTyping({}, 2, { mode: 'ask' }, 1000);
    const stopped = applyTyping(typing, 2, { mode: null }, 1200);

    assert.deepEqual(typists(stopped, [priya, jonas], 1, 1300), []);
});

test('a repeated signal keeps the place in line', () => {
    let state = applyTyping({}, 2, { mode: 'ask' }, 1000);
    state = applyTyping(state, 3, { mode: 'ask' }, 1100);
    state = applyTyping(state, 2, { mode: 'ask' }, 4000);

    assert.deepEqual(ids(typists(state, [priya, jonas, sam], 1, 4100)), [2, 3]);
});

test('a comment signal is not shown as writing to Claude', () => {
    const state = applyTyping({}, 2, { mode: 'comment' }, 1000);

    assert.deepEqual(typists(state, [priya, jonas], 1, 1100), []);
    assert.deepEqual(ids(typists(state, [priya, jonas], 1, 1100, 'comment')), [2]);
});

test('the sender comes from the socket, not the payload', () => {
    assert.deepEqual(readTypingPayload({ mode: 'ask', id: 7, text: 'secret' }), { mode: 'ask' });
    assert.deepEqual(readTypingPayload({ mode: null }), { mode: null });
    assert.equal(readTypingPayload({ mode: 'shout' }), null);
    assert.equal(readTypingPayload('x'), null);
    assert.equal(readTypingPayload(null), null);
});

test('signals are sent at most every three seconds', () => {
    assert.equal(shouldSend(null, 0), true);
    assert.equal(shouldSend(1000, 3999), false);
    assert.equal(shouldSend(1000, 4000), true);
});

test('the label names one, two or more people', () => {
    assert.equal(typingLabel([]), null);
    assert.equal(typingLabel([jonas]), 'Jonas is writing to Claude');
    assert.equal(typingLabel([jonas, priya]), 'Jonas and Priya are writing to Claude');
    assert.equal(typingLabel([jonas, priya, sam]), 'Jonas, Priya and 1 more are writing to Claude');
});

test('says who is writing a comment', () => {
    assert.equal(typingLabel([jonas], 'comment'), 'Jonas is writing a comment');
    assert.equal(typingLabel([jonas, priya], 'comment'), 'Jonas and Priya are writing comments');
    const more = v(4, 'Elena Costa');
    const another = v(5, 'Amir Khan');
    assert.equal(typingLabel([priya, jonas, sam, more], 'comment'), 'Priya, Jonas and 2 more are writing comments');
    assert.equal(typingLabel([], 'comment'), null);
    assert.equal(typingLabel([another]), 'Amir is writing to Claude');
});

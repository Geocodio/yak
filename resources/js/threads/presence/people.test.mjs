import assert from 'node:assert/strict';
import { test } from 'node:test';
import { namesSentence, othersOf, stackOf, uniqueMembers } from './people.ts';

const v = (id, firstName = `P${id}`) => ({ id, name: `${firstName} Example`, firstName, initials: 'PE', avatarUrl: null, colour: null });
const ids = (people) => people.map((person) => person.id);

test('one entry per person, however many tabs', () => {
    assert.deepEqual(ids(uniqueMembers([v(1), v(2), v(1)])), [1, 2]);
});

test('entries without an id are dropped', () => {
    assert.deepEqual(ids(uniqueMembers([v(null), v(3)])), [3]);
});

test('others leave me out', () => {
    assert.deepEqual(ids(othersOf([v(1), v(2), v(3)], 1)), [2, 3]);
});

test('nobody else with only my own tabs', () => {
    assert.deepEqual(othersOf([v(1), v(1)], 1), []);
});

test('the stack puts me first and counts the rest', () => {
    const stack = stackOf([v(2), v(3), v(1), v(4), v(5), v(6), v(7), v(8)], 1);

    assert.deepEqual(ids(stack.shown), [1, 2, 3, 4]);
    assert.equal(stack.hidden, 4);
});

test('no stack when I am alone', () => {
    assert.deepEqual(stackOf([v(1)], 1), { shown: [], hidden: 0 });
});

test('names one, two or more', () => {
    assert.equal(namesSentence([v(1, 'Priya')]), 'Priya');
    assert.equal(namesSentence([v(1, 'Priya'), v(2, 'Jonas')]), 'Priya and Jonas');
    assert.equal(namesSentence([v(1, 'Priya'), v(2, 'Jonas'), v(3, 'Sam')]), 'Priya, Jonas and 1 more');
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { insertMention, matchPeople, mentionQuery } from './mentions.ts';

const v = (id, name) => ({ id, name, firstName: name.split(' ')[0], initials: 'XX', avatarUrl: null, colour: null });
const people = [v(3, 'Sam Example'), v(2, 'Jonas Lund'), v(1, 'Priya Nair'), v(4, 'Elena Costa')];

test('finds the query at the caret', () => {
    assert.deepEqual(mentionQuery('hi @jo', 6), { start: 3, query: 'jo' });
    assert.deepEqual(mentionQuery('@', 1), { start: 0, query: '' });
    assert.deepEqual(mentionQuery('hi @jo there', 6), { start: 3, query: 'jo' });
    assert.deepEqual(mentionQuery('hi @jonas lu', 12), { start: 3, query: 'jonas lu' });
    assert.equal(mentionQuery('hi there', 8), null);
    assert.equal(mentionQuery(`@${'a'.repeat(41)}`, 42), null);
});

test('ignores an at sign inside a word or an email address', () => {
    assert.equal(mentionQuery('mail priya@acme', 15), null);
    assert.equal(mentionQuery('hi @@jo', 7), null);
});

test('finds the query right after bold or italic marks', () => {
    assert.deepEqual(mentionQuery('hi **@jo', 8), { start: 5, query: 'jo' });
    assert.deepEqual(mentionQuery('_@jo', 4), { start: 1, query: 'jo' });
    assert.equal(mentionQuery('mail priya_x@acme', 17), null);
});

test('ignores an at sign after a word and a bold or italic mark, or inside a code span', () => {
    assert.equal(mentionQuery('first_@sam', 10), null);
    assert.equal(mentionQuery('https://example.test/user_@sam', 30), null);
    assert.equal(mentionQuery('a*@sam', 6), null);
    assert.equal(mentionQuery('__init__@sam', 12), null);
    assert.equal(mentionQuery('use `x = *@sam', 14), null);
    assert.deepEqual(mentionQuery('*@sam', 5), { start: 1, query: 'sam' });
    assert.deepEqual(mentionQuery('("**@sam', 8), { start: 4, query: 'sam' });
});

test('stops at a newline', () => {
    assert.equal(mentionQuery('@jo\nnext', 8), null);
    assert.deepEqual(mentionQuery('@jo\n@pr', 7), { start: 4, query: 'pr' });
});

test('matches first and last names', () => {
    assert.deepEqual(matchPeople(people, '').map((p) => p.id), [4, 2, 1, 3]);
    assert.deepEqual(matchPeople(people, 'JO').map((p) => p.id), [2]);
    assert.deepEqual(matchPeople(people, 'lu').map((p) => p.id), [2]);
    assert.deepEqual(matchPeople(people, 'jonas l').map((p) => p.id), [2]);
    assert.deepEqual(matchPeople(people, 'x'), []);
    assert.equal(matchPeople(people, '', 2).length, 2);
});

test('inserts the full name and a space and moves the caret after it', () => {
    assert.deepEqual(insertMention('hi @jo there', 3, 6, people[1]), { text: 'hi @Jonas Lund  there', caret: 15 });
    assert.deepEqual(insertMention('@', 0, 1, people[2]), { text: '@Priya Nair ', caret: 12 });
});

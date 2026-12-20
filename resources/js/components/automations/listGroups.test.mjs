import assert from 'node:assert/strict';
import { test } from 'node:test';
import { groupRows } from './listGroups.ts';

const row = (key, over = {}) => ({ key, id: key, name: key, isBuiltIn: false, isMine: true, status: 'on', ...over });

test('failing, paused and waiting rows need attention, the rest are yours or built in, in the order given', () => {
    const groups = groupRows([
        row('a', { status: 'failing' }),
        row('b', { status: 'paused', isBuiltIn: true }),
        row('c'),
        row('d', { isBuiltIn: true }),
        row('e'),
        row('f', { isBuiltIn: true, id: null, status: 'failing' }),
    ], ['e']);

    assert.deepEqual(groups.map((group) => [group.title, group.rows.map((one) => one.key)]), [
        ['Needs attention', ['a', 'b', 'e', 'f']],
        ['Yours', ['c']],
        ['Built in', ['d']],
    ]);
});

test('an empty group is left out', () => {
    assert.deepEqual(groupRows([row('a', { isBuiltIn: true })]).map((group) => group.key), ['built-in']);
    assert.deepEqual(groupRows([]), []);
});

test('puts what somebody else on the team made in its own group', () => {
    assert.deepEqual(groupRows([row('a'), row('b', { isMine: false }), row('c', { isMine: false, id: null })]).map((group) => [group.key, group.rows.map((one) => one.key)]), [['yours', ['a']], ['team', ['b', 'c']]]);
});

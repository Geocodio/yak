import assert from 'node:assert/strict';
import { test } from 'node:test';
import { presenceColours } from './colours.ts';

const v = (id, colour = null) => ({ id, name: `P${id} Example`, firstName: `P${id}`, initials: 'PE', avatarUrl: null, colour });

test('a colour from the page wins over the join-time colour', () => {
    assert.equal(presenceColours([v(1, 2)], [v(1, 4)]).get(1), 4);
});

test('the member\'s own colour is kept', () => {
    assert.equal(presenceColours([v(1, 3)], []).get(1), 3);
});

test('provisional colours take the free slots in ascending user id', () => {
    const colours = presenceColours([v(9), v(4), v(1, 1), v(2, 2)], []);

    assert.equal(colours.get(4), 3);
    assert.equal(colours.get(9), 4);
});

test('no slot left gives no colour', () => {
    const colours = presenceColours([v(1, 1), v(2, 2), v(3, 3), v(4, 4), v(5, 5), v(6)], []);

    assert.equal(colours.get(6), null);
});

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

test('a provisional colour is the preferred slot of the id, else the next free slot in ascending id', () => {
    // 4 prefers slot 4; 9 prefers slot 4 as well, loses the tie and takes the lowest free slot.
    const colours = presenceColours([v(9), v(4), v(1, 1), v(2, 2)], []);

    assert.equal(colours.get(4), 4);
    assert.equal(colours.get(9), 3);
});

test('no slot left gives no colour', () => {
    const colours = presenceColours([v(1, 1), v(2, 2), v(3, 3), v(4, 4), v(5, 5), v(6)], []);

    assert.equal(colours.get(6), null);
});

test('a viewer never takes the colour of a participant who is not here', () => {
    // Priya (1) is here, Jonas (2) asked earlier and is away, Elena (7) only looks; 7 prefers Jonas's slot 2.
    const colours = presenceColours([v(1, 1), v(7)], [v(1, 1), v(2, 2)]);

    assert.ok([3, 4, 5].includes(colours.get(7)), `got ${colours.get(7)}`);
});

test('a person joining does not change the colours of those already here', () => {
    const before = presenceColours([v(3), v(4)], []);
    const after = presenceColours([v(3), v(4), v(1)], []);

    assert.equal(after.get(3), before.get(3));
    assert.equal(after.get(4), before.get(4));
    assert.notEqual(after.get(1), after.get(3));
    assert.notEqual(after.get(1), after.get(4));
});

test('a viewer takes the colour of someone away only when no other slot is free', () => {
    const colours = presenceColours([v(1, 1), v(9)], [v(1, 1), v(2, 2), v(3, 3), v(4, 4), v(5, 5)]);

    assert.equal(colours.get(9), 2);
});

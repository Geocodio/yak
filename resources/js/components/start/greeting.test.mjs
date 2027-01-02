import assert from 'node:assert/strict';
import { test } from 'node:test';
import { greeting } from './greeting.ts';

const at = (date, visit = {}) => greeting(new Date(date), { name: 'Jane', isFirst: false, isClear: false, ...visit });
/** Every line that one hour can bring. */
const during = (hour, visit) => new Set(Array.from({ length: 60 }, (_, minute) => at(`${hour}:${String(minute).padStart(2, '0')}:00`, visit)));

test('a moment of its own has one line', () => {
    assert.equal(at('2027-01-01T10:00:00', { isFirst: true }), "Hi Jane, I'm Yak.");
    assert.equal(at('2027-01-01T23:30:00'), 'Happy new year, Jane. First yak of 2027?');
    assert.deepEqual(during('2027-01-05T23'), new Set(['Still up, Jane?']));
    assert.deepEqual(during('2027-01-05T04'), new Set(['Still up, Jane?']));
});

test('any other visit takes turns, with the lines that fit the day', () => {
    assert.equal(during('2027-01-05T10').size, 4);
    assert.ok(during('2027-01-04T09').has('Monday, Jane. Pick a hill.'));
    assert.ok(!during('2027-01-04T12').has('Monday, Jane. Pick a hill.'));
    assert.ok(during('2027-01-08T12').has('One small one before the weekend?'));
    assert.ok(!during('2027-01-08T11').has('One small one before the weekend?'));
    assert.ok(during('2027-01-05T10', { isClear: true }).has('Clear skies, Jane.'));
});

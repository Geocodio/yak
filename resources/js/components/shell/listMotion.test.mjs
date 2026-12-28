import assert from 'node:assert/strict';
import { test } from 'node:test';
import { partsThatSlide } from './listMotion.ts';

const slides = (before, after) => [...partsThatSlide(before, after)].sort();

test('everything that keeps its order slides, so no part crosses another', () => {
    assert.deepEqual(slides(['title:working', 'row:a', 'row:b'], ['title:needs_you', 'row:new', 'title:working', 'row:a', 'row:b']), ['row:a', 'row:b', 'title:working']);
});

test('a row that changes its group fades, and every title and other row slides', () => {
    const before = ['title:needs_you', 'row:x', 'title:working', 'row:a', 'row:b'];

    assert.deepEqual(slides(before, ['title:needs_you', 'row:x', 'row:a', 'title:working', 'row:b']), ['row:b', 'row:x', 'title:needs_you', 'title:working']);
    // Two rows that pass one title still fade: the titles are what the eye holds on to.
    assert.deepEqual(slides(before, ['title:needs_you', 'row:x', 'row:a', 'row:b', 'title:working']), ['row:x', 'title:needs_you', 'title:working']);
});

test('a part that comes or goes never slides', () => {
    assert.deepEqual(slides(['title:working', 'row:a'], ['title:merged']), []);
    assert.deepEqual(slides([], ['title:working', 'row:a']), []);
});

test('a row that jumps inside its own group fades, and the fewest rows do', () => {
    assert.deepEqual(slides(['title:today', 'row:a', 'row:b', 'row:c'], ['title:today', 'row:c', 'row:a', 'row:b']), ['row:a', 'row:b', 'title:today']);
});

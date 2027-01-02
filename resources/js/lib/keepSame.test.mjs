import assert from 'node:assert/strict';
import { test } from 'node:test';
import { keepSame } from './keepSame.ts';

const rows = () => [{ key: 'a', steps: [{ id: 1 }] }, { key: 'b', steps: [] }];

test('equal data keeps its identity', () => {
    const previous = rows();

    assert.equal(keepSame(previous, rows()), previous);
});

test('only what changed is new', () => {
    const previous = rows();
    const next = [...rows(), { key: 'c', steps: [] }];
    next[0].steps.push({ id: 2 });
    const kept = keepSame(previous, next);

    assert.deepEqual(kept, next);
    assert.notEqual(kept[0], previous[0]);
    assert.equal(kept[0].steps[0], previous[0].steps[0]);
    assert.equal(kept[1], previous[1]);
});

test('a key or a row that goes away is a change', () => {
    assert.deepEqual(keepSame({ a: 1, b: undefined }, { a: 1 }), { a: 1 });
    assert.deepEqual(Object.keys(keepSame({ a: 1, b: undefined }, { a: 1, c: undefined })), ['a', 'c']);
    assert.deepEqual(keepSame([1, 2], [1]), [1]);
    assert.deepEqual(keepSame([], {}), {});
    assert.equal(keepSame({ a: 1 }, null), null);
});

test('a value that is not plain data is taken as it is', () => {
    const next = new Map([['a', 1]]);

    assert.equal(keepSame(new Map([['a', 1]]), next), next);
});

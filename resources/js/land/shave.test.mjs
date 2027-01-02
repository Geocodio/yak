import assert from 'node:assert/strict';
import { test } from 'node:test';
import { fullCoat, isBaldEnough, isStroke, shaveAlong, Shavings } from './shave.ts';

test('a stroke takes off the hair under the blade and leaves the rest', () => {
    const coat = fullCoat();
    const { left, off } = shaveAlong(coat, { x: -12, y: -60 }, { x: -12, y: -28 });

    assert.equal(left.length + off.length, coat.length);
    assert.ok(off.length > 0 && off.every(({ x }) => Math.abs(x + 12) < 5.6));
    assert.ok(left.every(({ x }) => Math.abs(x + 12) >= 5.6));
});

test('a press on one spot is no stroke', () => {
    assert.equal(isStroke({ x: 3, y: -40 }, { x: 3.1, y: -40.1 }), false);
    assert.equal(isStroke({ x: 3, y: -40 }, { x: 3, y: -39 }), true);
});

test('four strokes side by side are enough, and two are not', () => {
    const all = fullCoat().length;
    let coat = fullCoat();
    for (const [index, x] of [-14, -5, 5, 14].entries()) {
        coat = shaveAlong(coat, { x, y: -60 }, { x, y: -28 }).left;
        assert.equal(isBaldEnough(coat.length, all), index === 3);
    }
});

test('cut hair falls, piles up and lies still', () => {
    let seed = 1;
    const shavings = new Shavings(() => (seed = (seed * 16807) % 2147483647) / 2147483647);
    for (let count = 0; count < 600; count++) {
        shavings.drop({ x: 0, y: -40 });
    }
    assert.ok(shavings.tufts.length <= 400, 'there is an end to the hair');

    for (let frame = 0; frame < 400 && shavings.isFalling; frame++) {
        shavings.fall(1 / 60, frame / 60);
    }

    assert.equal(shavings.isFalling, false);
    assert.ok(shavings.tufts.every(({ y }) => y <= 0 && y >= -9));
    assert.ok(shavings.tufts.some(({ y }) => y < -1), 'the hair lies on other hair');
});

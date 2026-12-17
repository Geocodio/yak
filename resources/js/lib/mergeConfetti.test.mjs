import assert from 'node:assert/strict';
import { test } from 'node:test';
import { mergeConfettiShots } from './mergeConfetti.ts';

test('the confetti comes from both sides and the top of the window, not only from the button', () => {
    const shots = mergeConfettiShots({ x: 0.9, y: 0.05 }, 900);
    const origins = shots.map((shot) => shot.origin);

    assert.ok(origins.some(({ x, y }) => x === 0 && y === 1), 'a cannon in the bottom left corner');
    assert.ok(origins.some(({ x, y }) => x === 1 && y === 1), 'a cannon in the bottom right corner');
    assert.ok(origins.filter(({ y }) => y < 0).length >= 3, 'rain over the width of the top edge');
    assert.ok(origins.some(({ x, y }) => x === 0.9 && y === 0.05), 'a burst from the Merge button');
});

test('the corner cannons shoot harder on a taller window, within bounds', () => {
    const velocity = (height) => mergeConfettiShots(null, height)[0].startVelocity;

    assert.ok(velocity(1200) > velocity(700));
    assert.equal(velocity(200), 50);
    assert.equal(velocity(5000), 95);
});

test('without a button the burst comes from the top right corner', () => {
    assert.deepEqual(mergeConfettiShots(null, 800).at(-1).origin, { x: 0.93, y: 0.05 });
});

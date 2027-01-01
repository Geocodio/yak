import assert from 'node:assert/strict';
import { test } from 'node:test';
import { ringPath } from './contour.ts';

test('a ring is a closed path with the expected number of points', () => {
    const path = ringPath(100, 1, 1, 200, 2, 1.2);

    assert.ok(path.startsWith('M'));
    assert.ok(path.endsWith('Z'));
    assert.equal(path.split('L').length, 140);
});

test('rings are deterministic', () => {
    assert.equal(ringPath(300, 1.1, 0.9, 600, 2, 1.2), ringPath(300, 1.1, 0.9, 600, 2, 1.2));
});

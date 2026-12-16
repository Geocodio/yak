import assert from 'node:assert/strict';
import { test } from 'node:test';
import { BLACK_HOLE, blackHoleDuration, blackHoleRadius, blackHoleRings, coreCollapseKeyframes, coreOpenKeyframes, corePulseKeyframes, ringKeyframes, rowKeyframes, rowLeaveDelay, swallowDuration, swallowKeyframes } from './blackHole.ts';

test('the rings run from the edge of the field to the core, outermost first', () => {
    const rings = blackHoleRings(500);

    assert.equal(rings.length, BLACK_HOLE.rings);
    assert.ok(rings.every((ring) => ring.d.startsWith('M') && ring.d.endsWith('Z')));
    assert.deepEqual(rings.map((ring) => ring.delay), rings.map((_, index) => index * BLACK_HOLE.ringStagger));
    assert.ok(rings[0].opacity < rings.at(-1).opacity, 'the outer rings are fainter');
});

test('the field covers the corners of the page it swallows', () => {
    assert.ok(blackHoleRadius(1200, 800) > Math.hypot(600, 400));
});

test('the page, every ring and the core end out of sight', () => {
    const swallowEnd = swallowKeyframes().at(-1);
    assert.equal(swallowEnd.opacity, 0);
    assert.match(swallowEnd.transform, /^scale\(0\)/);
    assert.equal(ringKeyframes(0.5).at(-1).opacity, 0);
    assert.equal(coreCollapseKeyframes().at(-1).transform, 'scale(0)');
});

test('the core opens, breathes while the close runs without jumping between breaths, and collapses from open', () => {
    assert.equal(coreOpenKeyframes().at(-1).transform, 'scale(1)');
    assert.equal(corePulseKeyframes()[0].transform, corePulseKeyframes().at(-1).transform);
    assert.equal(coreCollapseKeyframes()[0].transform, 'scale(1)');
});

test('the page starts to fall in at once', () => {
    assert.ok(BLACK_HOLE.swallowDelay <= 100);
    assert.equal(swallowDuration(), BLACK_HOLE.swallowDelay + BLACK_HOLE.swallowTime);
});

test('the whole black hole plays in under two seconds', () => {
    const duration = blackHoleDuration();

    assert.equal(duration, swallowDuration() + BLACK_HOLE.collapseTime);
    assert.ok(duration < 2000);
});

test('the sidebar row fades, then folds, and is gone once the page has fallen in', () => {
    const frames = rowKeyframes(28);

    assert.equal(rowLeaveDelay() + BLACK_HOLE.rowFadeTime + BLACK_HOLE.rowFoldTime, swallowDuration());
    assert.deepEqual(frames.map((frame) => frame.height), ['28px', '28px', '0px']);
    assert.equal(frames[1].opacity, 0);
});

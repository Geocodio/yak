import assert from 'node:assert/strict';
import { test } from 'node:test';
import { BLACK_HOLE, blackHoleDuration, blackHoleRadius, blackHoleRings, coreCollapseKeyframes, coreOpenKeyframes, ringKeyframes, rowKeyframes, rowLeaveDelay, swallowDuration, swallowKeyframes } from './blackHole.ts';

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

test('the core opens and collapses from open', () => {
    assert.equal(coreOpenKeyframes().at(-1).transform, 'scale(1)');
    assert.equal(coreCollapseKeyframes()[0].transform, 'scale(1)');
});

test('it plays once and moves only what the GPU can run', () => {
    assert.equal(BLACK_HOLE.ringRounds, 1);

    for (const frame of [...swallowKeyframes(), ...ringKeyframes(0.5), ...coreOpenKeyframes(), ...coreCollapseKeyframes()]) {
        const moved = Object.keys(frame).filter((key) => key !== 'offset');
        assert.ok(moved.every((key) => key === 'transform' || key === 'opacity'), `only transform and opacity move, not ${moved.join(', ')}`);
    }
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

test('each ring sits in the smallest square that holds it, so its layer stays small', () => {
    const radius = 500;
    const rings = blackHoleRings(radius);

    for (const ring of rings) {
        const points = [...ring.d.matchAll(/[ML](-?[\d.]+) (-?[\d.]+)/g)].map(([, x, y]) => [Number(x) - radius, Number(y) - radius]);
        const reach = Math.max(...points.map(([x, y]) => Math.max(Math.abs(x), Math.abs(y))));
        assert.ok(reach <= ring.extent, `the ring reaches ${reach}, beyond ${ring.extent}`);
        assert.ok(ring.extent < reach * 1.2 + 10, 'the square is not much larger than the ring');
    }
    assert.ok(rings.at(-1).extent < rings[0].extent / 4, 'the inner rings get small layers');
});

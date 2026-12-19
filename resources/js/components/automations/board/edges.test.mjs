import assert from 'node:assert/strict';
import test from 'node:test';
import { curveBetween, layoutEdges, pointAt } from './edges.ts';

const left = { x: 0, y: 0, width: 100, height: 40 };
const right = { x: 200, y: 60, width: 100, height: 40 };

test('a flow runs from the right side of a box to the left side of the next, and stops short of the box', () => {
    const curve = curveBetween(left, right, 'flow');
    assert.deepEqual(curve.points[0], [100, 20]);
    assert.deepEqual(curve.points[3], [198, 80]);
    assert.deepEqual(pointAt(curve, 0), [100, 20]);
    assert.deepEqual(pointAt(curve, 1), [198, 80]);
});

test('the middle of a flow is halfway across', () => {
    const [x, y] = pointAt(curveBetween(left, right, 'flow'), 0.5);
    assert.equal(Math.round(x), 150);
    assert.equal(Math.round(y), 50);
});

test('a down line leaves the bottom centre and arrives at the top centre', () => {
    const above = { x: 0, y: 0, width: 100, height: 40 };
    const below = { x: 0, y: 100, width: 100, height: 40 };
    const curve = curveBetween(above, below, 'down');
    assert.deepEqual(curve.points, [[50, 40], [50, 98]]);
});

test('an edge whose box is not drawn is left out', () => {
    const laid = layoutEdges({ a: left }, [{ from: 'a', to: 'b', shape: 'flow', style: 'live' }]);
    assert.deepEqual(laid, []);
});

test('a label sits beside a vertical line and on a flow', () => {
    const rects = { a: left, b: right, c: { x: 0, y: 100, width: 100, height: 40 } };
    const [flow, down] = layoutEdges(rects, [
        { from: 'a', to: 'b', shape: 'flow', style: 'live', label: '11 runs' },
        { from: 'a', to: 'c', shape: 'down', style: 'live', label: '7 went on' },
    ]);
    assert.equal(flow.label.text, '11 runs');
    assert.equal(Math.round(flow.label.x), 150);
    assert.ok(down.label.x > 50);
    assert.match(flow.d, /^M100 20 C/);
});

test('an edge without text has no label', () => {
    const [edge] = layoutEdges({ a: left, b: right }, [{ from: 'a', to: 'b', shape: 'flow', style: 'live', label: '' }]);
    assert.equal(edge.label, null);
});

test('a pair draws a line down and a line back up', () => {
    const [edge] = layoutEdges({ a: left, c: { x: 0, y: 100, width: 100, height: 40 } }, [{ from: 'a', to: 'c', shape: 'pair', style: 'live' }]);
    assert.equal((edge.d.match(/M/g) ?? []).length, 2);
});

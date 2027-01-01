import assert from 'node:assert/strict';
import { test } from 'node:test';
import { PALETTES, blendPalettes, drawLand } from './drawLand.ts';

/** A canvas that writes down each shape: how it is put down, and in which colors. */
function paper() {
    const fills = [];
    const context = {
        globalCompositeOperation: 'source-over',
        fillStyle: '',
        clearRect() {},
        beginPath() { this.points = []; },
        moveTo() {},
        lineTo(x, y) { this.points.push([x, y]); },
        createLinearGradient: () => ({ stops: [], addColorStop(offset, color) { this.stops.push(color); } }),
        fill() { fills.push({ how: this.globalCompositeOperation, stops: this.fillStyle.stops ?? [], top: Math.min(...this.points.map(([, y]) => y)) }); },
    };

    return { context, fills };
}

const frame = { width: 900, height: 600, place: { summitX: 600, summitY: 500, scale: 1 }, palette: PALETTES.day, pan: 0, raise: null, tint: null };

test('draws from far to near, and no ridge shines through the one before it', () => {
    const { context, fills } = paper();
    drawLand(context, frame);

    assert.deepEqual(fills.map(({ how }) => how), Array(5).fill(['destination-out', 'source-over']).flat());
    const tops = fills.filter(({ how }) => how === 'source-over').map(({ top }) => top);
    assert.deepEqual(tops.slice(0, 4), tops.slice(0, 4).sort((a, b) => a - b));
});

test('stays see-through, so every page color and theme shows behind it', () => {
    const { context, fills } = paper();
    drawLand(context, frame);
    const alphas = fills.filter(({ how }) => how === 'source-over').map(({ stops }) => Number(stops[0].match(/([\d.]+)\)$/)[1]));

    assert.deepEqual(alphas, [0.34, 0.39, 0.44, 0.49, 0.38]);
});

test('a tint takes the place of every color of the day', () => {
    const { context, fills } = paper();
    drawLand(context, { ...frame, tint: [10, 20, 30] });
    const stops = fills.filter(({ how }) => how === 'source-over').flatMap(({ stops }) => stops);

    assert.ok(stops.length > 0 && stops.every((stop) => stop.startsWith('rgba(10,20,30,')), `${stops}`);
});

test('one light becomes the next', () => {
    assert.deepEqual(blendPalettes(PALETTES.day, PALETTES.evening, 0), PALETTES.day);
    assert.deepEqual(blendPalettes(PALETTES.day, PALETTES.evening, 1), PALETTES.evening);
    assert.equal(blendPalettes(PALETTES.day, PALETTES.evening, 0.5).front[0], (PALETTES.day.front[0] + PALETTES.evening.front[0]) / 2);
});

test('a pane without a size gets no drawing', () => {
    for (const [width, height, scale] of [[0, 0, 0], [0, 600, 0], [600, 0, 0], [600, 20, 0]]) {
        const { context, fills } = paper();
        drawLand(context, { ...frame, width, height, place: { summitX: width / 2, summitY: height - 50, scale } });

        assert.deepEqual(fills, [], `${width}x${height}`);
    }
});

test('a finished step raises the far ridges, and the near ones stay', () => {
    const tops = (raise) => {
        const { context, fills } = paper();
        drawLand(context, { ...frame, raise });

        return fills.filter(({ how }) => how === 'source-over').map(({ top }) => top);
    };
    const [flat, raised] = [tops([0, 0, 0, 0]), tops([0, 1, 0, 0])];

    assert.ok(raised[0] < flat[0] - 40, `${raised[0]} ${flat[0]}`);
    assert.deepEqual(raised.slice(2), flat.slice(2));
});

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { frontTop, heightAt, msUntilNextTime, raiseCenters, ridgeTop, startPlace, timeOfDay, waitPlace } from './landShape.ts';

const land = JSON.parse(readFileSync(new URL('./land.json', import.meta.url), 'utf8'));
const at = (time) => new Date(`2027-01-15T${time}`);

test('the light changes at five, ten, seventeen and twenty-one', () => {
    const times = { '04:59:59': 'night', '05:00:00': 'morning', '09:59:59': 'morning', '10:00:00': 'day', '16:59:59': 'day', '17:00:00': 'evening', '20:59:59': 'evening', '21:00:00': 'night', '00:00:00': 'night' };

    for (const [time, expected] of Object.entries(times)) {
        assert.equal(timeOfDay(at(time)), expected, time);
    }
});

test('it knows how long the light stays', () => {
    assert.equal(msUntilNextTime(at('16:59:30')), 30_000);
    assert.equal(msUntilNextTime(at('23:00:00')), 6 * 3_600_000);
    assert.equal(msUntilNextTime(at('05:00:00')), 5 * 3_600_000);
});

test('a ridge wraps round, so it can pass by for ever', () => {
    const heights = land.ridges[0].heights;

    for (const x of [0, 13, 801.5, 1599]) {
        assert.equal(heightAt(heights, x), heightAt(heights, x + 1600));
        assert.equal(heightAt(heights, x), heightAt(heights, x - 1600));
    }
    assert.ok(Math.abs(heightAt(heights, 1) - (heights[0] + heights[1]) / 2 / 999) < 1e-9);
    assert.ok(Math.abs(heightAt(heights, 1599) - (heights[799] + heights[0]) / 2 / 999) < 1e-9);
});

test('the yak stands on the highest point around it', () => {
    for (let x = -60; x <= 60; x++) {
        assert.ok(frontTop(x) <= frontTop(0), `${x}`);
    }
});

test('every setup step has a mountain of its own in the pane', () => {
    assert.deepEqual(raiseCenters(4), [-330, -110, 130, 345]);
    assert.deepEqual(raiseCenters(0), []);

    for (const count of [1, 2, 3, 6, 9]) {
        const centers = raiseCenters(count);
        assert.equal(new Set(centers).size, count);
        assert.deepEqual(centers, [...centers].sort((a, b) => a - b));
        assert.ok(centers.every((center) => center >= -330 && center <= 345));
    }
});

test('a finished step raises its mountain and leaves the others alone', () => {
    const before = ridgeTop(0, 345, 0, [0, 0, 0, 0]);

    assert.ok(ridgeTop(0, 345, 0, [0, 0, 0, 1]) > before * 2);
    assert.ok(Math.abs(ridgeTop(0, 345, 0, [1, 0, 0, 0]) - before) < 0.5);
});

test('the land leaves the composer free in every window', () => {
    assert.deepEqual(startPlace(922, 660), { summitX: 655, summitY: 564, scale: 1 });
    assert.deepEqual(startPlace(382, 678), { summitX: 351, summitY: 618, scale: 0.66 });
    assert.ok(startPlace(800, 320).scale <= 0.5);
});

test('every mountain of a wait fits in its pane', () => {
    for (const [width, height] of [[300, 600], [390, 700], [760, 800], [1400, 900], [900, 200]]) {
        const { summitX, summitY, scale } = waitPlace(width, height);

        for (const center of raiseCenters(4)) {
            assert.ok(summitX + center * scale > 0 && summitX + center * scale < width, `${width}`);
        }
        assert.ok(summitY - 300 * scale >= 0, `${height}`);
    }
});

test('the shared numbers are complete', () => {
    assert.equal(land.ridges.length, 4);
    for (const heights of [...land.ridges.map((ridge) => ridge.heights), land.front]) {
        assert.equal(heights.length, land.span / land.step);
        assert.ok(heights.every((height) => Number.isInteger(height) && height >= 0 && height <= 999));
    }
    assert.deepEqual(Object.keys(land.palettes), ['morning', 'day', 'evening', 'night']);
});

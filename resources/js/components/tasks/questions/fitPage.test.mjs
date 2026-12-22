import assert from 'node:assert/strict';
import { test } from 'node:test';
import { UNMEASURED, fitPage, measureInNewBox, measurePage } from './fitPage.ts';

test('lays a page out at desktop width in a narrow box', () => {
    assert.deepEqual(fitPage({ width: 400, height: 300 }, null), { width: 800, height: 600, scale: 0.5 });
    assert.deepEqual(fitPage({ width: 1000, height: 500 }, null), { width: 1000, height: 500, scale: 1 });
});

test('scales a taller page down until all of it fits', () => {
    assert.deepEqual(fitPage({ width: 1000, height: 500 }, 625), { width: 1000, height: 625, scale: 0.8 });
});

test('cuts a very long page off at half scale', () => {
    assert.deepEqual(fitPage({ width: 1000, height: 500 }, 9000), { width: 1000, height: 1000, scale: 0.5 });
});

/** What is known after a frame of this height showed the page, and then grew until it fitted; `heightIn` gives the page's height in a frame. */
function settle(heightIn, frame, measure = UNMEASURED) {
    for (let report = 0; report < 20; report += 1) {
        const pageHeight = Math.max(frame, heightIn(frame));
        measure = measurePage(measure, { pageHeight, cutOff: pageHeight - frame });
        frame = Math.max(frame, measure.height ?? 0);
    }

    return measure;
}

test('takes the height of a page that is cut off, and nothing from one that fits', () => {
    assert.equal(settle(() => 1100, 600).height, 1100);
    assert.equal(settle(() => 400, 600).height, null);
});

test('does not chase a page that is as tall as its window', () => {
    assert.equal(settle((frame) => frame + 32, 600).height, 632);
    assert.equal(settle((frame) => Math.max(900, frame) + 32, 600).height, 964);
    assert.equal(settle((frame) => frame * 3, 600).height, 1800);
});

test('takes content that arrives later, also in a page as tall as its window', () => {
    assert.equal(settle(() => 1500, 1100, settle(() => 1100, 600)).height, 1500);
    assert.equal(settle((frame) => Math.max(900, frame) + 32, 632, settle((frame) => frame + 32, 600)).height, 932);
});

test('measures a page that follows its window again in a new box, and keeps the height of one that fitted', () => {
    assert.equal(measureInNewBox(settle((frame) => frame + 32, 600)).height, null);
    assert.equal(measureInNewBox(measurePage(UNMEASURED, { pageHeight: 1100, cutOff: 500 })).height, null);
    assert.equal(measureInNewBox(settle(() => 1100, 600)).height, 1100);
});

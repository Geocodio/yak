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
    assert.equal(settle((frame) => Math.max(900, frame) + 32, 632, settle((frame) => frame + 32, 600)).height, 964);
});

test('does not mistake content that arrives while the frame grows for a page that follows its window', () => {
    const first = measurePage(UNMEASURED, { pageHeight: 900, cutOff: 300 });
    const late = measurePage(first, { pageHeight: 1250, cutOff: 350 });

    assert.equal(late.height, 1250);
    assert.deepEqual(measurePage(late, { pageHeight: 1250, cutOff: 0 }), { height: 1250, cutOff: 0, frame: 900, rest: 0, fallback: null });
});

test('shows the last rows of a page that kept adding rows while its frame grew', () => {
    let measure = UNMEASURED;

    // Each taller frame is reported with one more row, so the page looks like one that follows its window.
    for (const [frame, pageHeight] of [[600, 660], [660, 720], [720, 780]]) {
        measure = measurePage(measure, { pageHeight, cutOff: pageHeight - frame });
    }

    assert.deepEqual([measure.height, measure.rest], [660, 60]);
    // Back in the smaller frame more is cut off than before, and one last row of 60 px arrives while it grows again.
    measure = measurePage(measure, { pageHeight: 780, cutOff: 120 });
    measure = measurePage(measure, { pageHeight: 840, cutOff: 60 });
    assert.equal(measure.height, 840);
    assert.equal(measurePage(measure, { pageHeight: 840, cutOff: 0 }).height, 840);
});

test('goes back to the first height when a second taller frame does not help either, also after a repeated report', () => {
    const first = measurePage(UNMEASURED, { pageHeight: 632, cutOff: 32 });
    const tried = measurePage(first, { pageHeight: 664, cutOff: 32 });
    const repeated = measurePage(tried, { pageHeight: 664, cutOff: 32 });
    const settled = measurePage(repeated, { pageHeight: 696, cutOff: 32 });

    assert.equal(repeated.height, 664);
    assert.deepEqual([settled.height, settled.rest], [632, 32]);
    assert.equal(measurePage(settled, { pageHeight: 664, cutOff: 32 }), settled);
});

test('measures a page that follows its window again in a new box, and keeps the height of one that fitted', () => {
    assert.equal(measureInNewBox(settle((frame) => frame + 32, 600)).height, null);
    assert.equal(measureInNewBox(measurePage(UNMEASURED, { pageHeight: 1100, cutOff: 500 })).height, null);
    assert.equal(measureInNewBox(settle(() => 1100, 600)).height, 1100);
});

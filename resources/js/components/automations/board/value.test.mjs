import assert from 'node:assert/strict';
import test from 'node:test';
import { chartLabel, chartModel, deltaText, formatReading, niceStep, summarizeSeries, valueAt } from './value.ts';

const series = (values, unit = 's') => ({ name: 'CI run-time', unit, points: values.map((value, i) => ({ at: `2026-12-${String(4 + i).padStart(2, '0')}T06:00:00Z`, value, runId: i })) });

test('seconds read as minutes and seconds, longer ones as hours', () => {
    assert.equal(formatReading(860, 's'), '14m 20s');
    assert.equal(formatReading(605, 'seconds'), '10m 05s');
    assert.equal(formatReading(42, 's'), '42s');
    assert.equal(formatReading(3900, 's'), '1h 05m');
    assert.equal(formatReading(2, 'min'), '2m 00s');
});

test('other units keep their number and unit', () => {
    assert.equal(formatReading(12.345, '%'), '12.35%');
    assert.equal(formatReading(3, null), '3');
    assert.equal(formatReading(1.5, 'GB'), '1.5 GB');
    assert.equal(formatReading(250, 'ms'), '250ms');
});

test('a series is summed up by where it started and where it is', () => {
    const summary = summarizeSeries(series([860, 800, 602]).points);
    assert.deepEqual(summary, { first: 860, last: 602, delta: -258, deltaPercent: -30, count: 3 });
    assert.equal(deltaText(summary), '−30%');
    assert.equal(summarizeSeries([]), null);
});

test('a start at zero has no percentage, and no movement says so', () => {
    assert.equal(deltaText(summarizeSeries(series([0, 5]).points)), 'higher');
    assert.equal(deltaText(summarizeSeries(series([5, 5]).points)), 'no change');
    assert.equal(deltaText(summarizeSeries(series([100, 104]).points)), '+4%');
});

test('the axis step is round', () => {
    for (const span of [0.8, 3, 7, 40, 900]) {
        const step = niceStep(span);
        assert.ok([1, 2, 5].includes(Number((step / 10 ** Math.floor(Math.log10(step))).toFixed(6))), `${span} gave ${step}`);
    }
});

test('the chart puts the first reading on the left edge and the last on the right edge, and a lower value lower down', () => {
    const model = chartModel(series([860, 800, 602]), []);
    assert.equal(model.points[0].x, 44);
    assert.equal(model.points[2].x, 592);
    assert.ok(model.points[2].y > model.points[0].y, 'a lower number is drawn lower');
    assert.ok(model.yTicks.length >= 2);
    assert.match(model.line, /^M44\.0 /);
    assert.match(model.area, /Z$/);
});

test('one reading is drawn in the middle, and nothing gives no chart', () => {
    assert.equal(chartModel(series([5]), []).points[0].x, 318);
    assert.equal(chartModel({ name: 'x', unit: null, points: [] }, []), null);
});

test('a pull request marker sits on the line at its time, and one outside the range is held at the edge', () => {
    const readings = series([100, 80, 60]);
    const model = chartModel(readings, [
        { number: 1, title: null, url: null, state: 'merged', at: '2026-12-05T06:00:00Z' },
        { number: 2, title: null, url: null, state: 'open', at: '2026-12-30T06:00:00Z' },
    ]);
    assert.equal(model.markers[0].y, model.points[1].y);
    assert.equal(model.markers[1].x, 592);
});

test('the value between two readings is on a straight line between them', () => {
    assert.equal(valueAt(series([100, 80]).points, '2026-12-04T18:00:00Z'), 90);
});

test('the label for a screen reader names both ends and the merged pull requests', () => {
    const readings = series([860, 605]);
    const text = chartLabel(readings, summarizeSeries(readings.points), [{ number: 1, title: null, url: null, state: 'merged', at: readings.points[0].at }], () => 'Dec 4');
    assert.match(text, /from 14m 20s on Dec 4 to 10m 05s on Dec 4, with 1 merged pull request on the way/);
});

test('leaves out a marker that has no date', () => {
    const model = chartModel(
        { name: 'n', unit: null, points: [{ at: '2026-03-01T00:00:00Z', value: 1, runId: 1 }, { at: '2026-03-02T00:00:00Z', value: 2, runId: 2 }] },
        [{ number: 1, title: null, url: null, state: 'open', at: '' }],
    );

    assert.equal(model.markers.length, 0);
});

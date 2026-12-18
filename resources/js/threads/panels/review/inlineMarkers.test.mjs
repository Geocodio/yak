import assert from 'node:assert/strict';
import { test } from 'node:test';
import { splitAtMarkers, unplacedMarkers } from './inlineMarkers.ts';

const lines = [
    { oldNumber: 1, newNumber: 1 },
    { oldNumber: 2, newNumber: null },
    { oldNumber: null, newNumber: 2 },
    { oldNumber: 3, newNumber: 3 },
];

test('cuts after the line of the marker on its own side', () => {
    const parts = splitAtMarkers(lines, [{ side: 'old', line: 2, id: 'a' }, { side: 'new', line: 3, id: 'b' }]);

    assert.deepEqual(parts.map((part) => part.lines.length), [2, 2]);
    assert.deepEqual(parts.map((part) => part.markers.map((marker) => marker.id)), [['a'], ['b']]);
});

test('an old line number does not match an added line, nor a new one a removed line', () => {
    assert.deepEqual(splitAtMarkers(lines, [{ side: 'new', line: 2 }]).map((part) => part.lines.length), [3, 1]);
});

test('without markers the lines stay one run', () => {
    assert.deepEqual(splitAtMarkers(lines, []).map((part) => part.lines.length), [4]);
});

test('two markers on one line are drawn together', () => {
    const parts = splitAtMarkers(lines, [{ side: 'old', line: 1, id: 'a' }, { side: 'old', line: 1, id: 'b' }]);

    assert.deepEqual(parts[0].markers.map((marker) => marker.id), ['a', 'b']);
});

test('a marker whose line is not shown is unplaced', () => {
    const visible = { old: new Map([[1, 'x']]), new: new Map([[1, 'x']]) };

    assert.deepEqual(unplacedMarkers([{ side: 'old', line: 1 }, { side: 'old', line: 9 }, { side: 'new', line: 4 }], visible), [{ side: 'old', line: 9 }, { side: 'new', line: 4 }]);
});

test('a marker on a removed line waits until the changes that replace it have been drawn', () => {
    const changed = [
        { kind: 'context', oldNumber: 1, newNumber: 1 },
        { kind: 'removed', oldNumber: 2, newNumber: null },
        { kind: 'added', oldNumber: null, newNumber: 2 },
        { kind: 'context', oldNumber: 3, newNumber: 3 },
    ];
    const parts = splitAtMarkers(changed, [{ side: 'old', line: 2, id: 'a' }]);

    assert.deepEqual(parts.map((part) => part.lines.length), [3, 1]);
    assert.deepEqual(parts[0].markers.map((marker) => marker.id), ['a']);
});

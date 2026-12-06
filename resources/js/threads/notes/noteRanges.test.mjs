import assert from 'node:assert/strict';
import { test } from 'node:test';
import { firstLineOf, lineLabel, notesOnLines, selectionRange } from './noteRanges.ts';

const note = (id, path, side, startLine, endLine) => ({ id, number: id, surface: 'code', anchor: { repo: 'acme/widgets', path, side, startLine, endLine, lines: [] } });

test('labels one line and a range', () => {
    assert.equal(lineLabel(22, 22), 'line 22');
    assert.equal(lineLabel(22, 24), 'lines 22 to 24');
});

test('orders a reversed selection', () => {
    assert.deepEqual(selectionRange(24, 22), { startLine: 22, endLine: 24 });
    assert.deepEqual(selectionRange(5, 5), { startLine: 5, endLine: 5 });
});

test('caps a selection at 200 lines from its start', () => {
    assert.deepEqual(selectionRange(1, 900), { startLine: 1, endLine: 200 });
    assert.deepEqual(selectionRange(900, 1), { startLine: 701, endLine: 900 });
});

test('maps every covered line of a path and side to its notes', () => {
    const a = note(1, 'a.ts', 'new', 2, 3);
    const b = note(2, 'a.ts', 'file', 3, 3);
    const c = note(3, 'a.ts', 'old', 3, 3);
    const d = note(4, 'b.ts', 'new', 3, 3);
    const map = notesOnLines([a, b, c, d], 'a.ts', 'new');

    assert.deepEqual([...map.keys()], [2, 3]);
    assert.deepEqual(map.get(3)?.map((entry) => entry.id), [1, 2]);
    assert.deepEqual([...notesOnLines([a, b, c, d], 'a.ts', 'old').keys()], [3]);
});

test('names the first line of a note', () => {
    assert.equal(firstLineOf(note(1, 'a.ts', 'new', 7, 9)), 7);
});

test('ignores shared-file notes on code lines', () => {
    const code = note(1, 'a.ts', 'new', 2, 3);
    const element = { id: 2, number: 2, surface: 'shared_file', anchor: { artifactId: 'x', fileName: 'a.ts', version: 1, yakId: null, selector: 'body', tag: 'div', text: '' } };

    assert.deepEqual([...notesOnLines([code, element], 'a.ts', 'new').keys()], [2, 3]);
    assert.equal(firstLineOf(element), 0);
});

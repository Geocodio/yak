import assert from 'node:assert/strict';
import { test } from 'node:test';
import { firstLineOf, lineLabel, notesOnLines, placeDrafts, selectionRange } from './noteRanges.ts';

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

test('places a draft on its first visible line and drops one whose lines are not shown', () => {
    const visible = { old: new Map([[4, 'a']]), new: new Map([[22, 'b'], [23, 'c'], [30, 'd']]) };
    const draft = (id, repo, path, side, startLine, endLine) => ({ person: { id }, text: 'x', anchor: { kind: 'lines', repo, path, side, startLine, endLine } });
    const file = { repo: 'acme/widgets', path: 'a.ts' };
    const placed = placeDrafts(
        [
            draft(1, 'acme/widgets', 'a.ts', 'new', 21, 24),
            draft(2, 'acme/widgets', 'a.ts', 'file', 30, 31),
            draft(3, 'acme/widgets', 'a.ts', 'old', 4, 4),
            draft(4, 'acme/widgets', 'a.ts', 'new', 40, 41),
            draft(5, 'acme/widgets', 'b.ts', 'new', 22, 22),
            draft(6, 'other/repo', 'a.ts', 'new', 22, 22),
            { person: { id: 7 }, text: 'x', anchor: { kind: 'element', element: {} } },
        ],
        file,
        visible,
    );

    assert.deepEqual([...placed.keys()], ['new:22', 'new:30', 'old:4']);
    assert.deepEqual(placed.get('new:22')?.map((entry) => entry.person.id), [1]);
    assert.deepEqual(placed.get('new:30')?.map((entry) => entry.person.id), [2]);
});

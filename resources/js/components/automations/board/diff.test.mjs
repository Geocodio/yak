import assert from 'node:assert/strict';
import test from 'node:test';
import { diffChipText, diffStats, foldDiff, lineDiff } from './diff.ts';

test('a changed line is one removed and one added line, with the numbers of each side', () => {
    const lines = lineDiff('# Memory\nbaseline 14m\nend', '# Memory\nbaseline 10m\nend');
    assert.deepEqual(lines.map((line) => [line.kind, line.text]), [['ctx', '# Memory'], ['del', 'baseline 14m'], ['add', 'baseline 10m'], ['ctx', 'end']]);
    assert.deepEqual([lines[1].oldNumber, lines[1].newNumber, lines[2].oldNumber, lines[2].newNumber], [2, null, null, 2]);
});

test('text that was empty is all additions, and text that went empty is all removals', () => {
    assert.deepEqual(lineDiff('', 'a\nb').map((line) => line.kind), ['add', 'add']);
    assert.deepEqual(lineDiff('a\nb', '').map((line) => line.kind), ['del', 'del']);
    assert.deepEqual(lineDiff('', ''), []);
});

test('the same text has no change', () => {
    assert.deepEqual(diffStats(lineDiff('a\nb\n', 'a\nb')), { added: 0, removed: 0 });
});

test('windows line endings do not count as a change', () => {
    assert.deepEqual(diffStats(lineDiff('a\r\nb', 'a\nb')), { added: 0, removed: 0 });
});

test('the stats and the chip count lines', () => {
    const stats = diffStats(lineDiff('a\nb\nc', 'a\nx\ny\nc\nd'));
    assert.deepEqual(stats, { added: 3, removed: 1 });
    assert.equal(diffChipText(stats), '+3 −1');
    assert.equal(diffChipText({ added: 0, removed: 2 }), '−2');
    assert.equal(diffChipText({ added: 0, removed: 0 }), null);
});

test('unchanged lines far from a change fold into one row that says how many', () => {
    const before = Array.from({ length: 20 }, (_, i) => `line ${i}`).join('\n');
    const after = before.replace('line 10', 'line ten');
    const rows = foldDiff(lineDiff(before, after), 1);
    assert.deepEqual(rows.filter((row) => row.kind === 'fold').map((row) => row.hidden), [9, 8]);
    assert.equal(rows.filter((row) => row.kind === 'add').length, 1);
});

test('a diff with nothing to fold keeps every row', () => {
    assert.equal(foldDiff(lineDiff('a', 'b')).length, 2);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { classifyFinding, summarizeTouches, touchedOldLines } from './rangeTouches.ts';

const patch = ['@@ -8,5 +8,6 @@', ' keep8', ' keep9', '-old10', '+new10', '+extra', ' keep11', ' keep12', '@@ -40,0 +42,2 @@', '+added', '+added2', ''].join('\n');

test('a removed line and the insertion points count as touched old lines', () => {
    assert.deepEqual([...touchedOldLines(patch)].sort((a, b) => a - b), [10, 11, 40, 41]);
});

test('a line inside a hunk with no change is not touched', () => {
    assert.equal(touchedOldLines(patch).has(8), false);
    assert.equal(touchedOldLines(patch).has(12), false);
});

const file = (path, extra = {}) => ({ path, oldPath: null, status: 'modified', additions: 1, deletions: 1, patch, ...extra });

test('lines changed within three lines of a finding read as near', () => {
    assert.equal(classifyFinding({ file: 'a.php', line: 12, startLine: null }, [file('a.php')]), 'near');
    assert.equal(classifyFinding({ file: 'a.php', line: 13, startLine: null }, [file('a.php')]), 'near');
});

test('a changed file whose lines are far from the finding reads as elsewhere', () => {
    assert.equal(classifyFinding({ file: 'a.php', line: 200, startLine: null }, [file('a.php')]), 'elsewhere');
});

test('a range of lines is near when any of its lines is', () => {
    assert.equal(classifyFinding({ file: 'a.php', line: 20, startLine: 10 }, [file('a.php')]), 'near');
});

test('a file without a patch is changed but unknown; a removed file is near; a renamed file is found by its old path', () => {
    assert.equal(classifyFinding({ file: 'a.php', line: 5, startLine: null }, [file('a.php', { patch: null })]), 'unknown');
    assert.equal(classifyFinding({ file: 'a.php', line: 5, startLine: null }, [file('a.php', { status: 'removed' })]), 'near');
    assert.equal(classifyFinding({ file: 'old.php', line: 10, startLine: null }, [file('new.php', { oldPath: 'old.php', status: 'renamed' })]), 'near');
});

test('a file the commits did not change is untouched', () => {
    assert.equal(classifyFinding({ file: 'b.php', line: 10, startLine: null }, [file('a.php')]), 'untouched');
});

test('summarizing counts the findings in files the commits left alone', () => {
    const findings = [
        { file: 'a.php', line: 10, startLine: null },
        { file: 'a.php', line: 300, startLine: null },
        { file: 'b.php', line: 1, startLine: null },
        { file: 'c.php', line: 1, startLine: null },
    ];
    const { touching, untouchedCount } = summarizeTouches(findings, [file('a.php')]);

    assert.deepEqual(touching.map((entry) => entry.touch), ['near', 'elsewhere']);
    assert.equal(untouchedCount, 2);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { commentFrom, isPlaceGone, isWorthReading, parsePlace, placeLabel, readyQuestions } from './places.ts';

test('a place is read, also when the path has a colon', () => {
    assert.deepEqual(parsePlace('code:a:b/File.php:RIGHT:12'), { kind: 'code', path: 'a:b/File.php', side: 'RIGHT', line: 12 });
    assert.deepEqual(parsePlace('issue:ABC-1:3'), { kind: 'issue', identifier: 'ABC-1', line: 3 });
    assert.equal(placeLabel('video:75'), 'Video at 1:15');
    assert.equal(placeLabel('app:next-watering'), 'In the running app');
});

test('the ready questions fit the place', () => {
    assert.equal(readyQuestions('code:a.php:RIGHT:1')[0], 'Why is this needed?');
    assert.deepEqual(readyQuestions('all', 'tests'), ['Why does this check fail?']);
});

test('a comment from an answer has no line of sources and no links', () => {
    assert.equal(commentFrom('See [line 4](#code:a.php:RIGHT:4).\n\n[a.php:4](#code:a.php:RIGHT:4)'), 'See line 4.');
    assert.equal(commentFrom('Only [ABC-1](#issue:ABC-1:2) says so.'), 'Only ABC-1 says so.');
});

test('a last line that says more than its sources stays', () => {
    assert.equal(commentFrom('Yes.\nBut [line 4](#code:a.php:RIGHT:4) breaks.'), 'Yes.\nBut line 4 breaks.');
    assert.equal(commentFrom('Yes.\nSource: [a](#pr:2) and [b](#pr:3).'), 'Yes.');
});

test('a path with parentheses leaves nothing of its link', () => {
    assert.equal(commentFrom('See [page](#code:app/(auth)/page.tsx:RIGHT:4) here.'), 'See page here.');
});

test('a line that moved is still there, a changed or removed one is gone', () => {
    assert.equal(isPlaceGone('code:a.php:RIGHT:1', 'return true;', ['x', '    return true;']), false);
    assert.equal(isPlaceGone('code:a.php:RIGHT:1', 'return true;', ['return false;']), true);
    assert.equal(isPlaceGone('code:a.php:RIGHT:1', 'return true;', null), true);
    assert.equal(isPlaceGone('all', null, null), false);
});

test('a question of another pull request is read for once, a known one every time', () => {
    const asked = new Set();
    assert.deepEqual([9, 9, 1, 1].map((id) => isWorthReading(id, [{ id: 1 }], asked)), [true, false, true, true]);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { codePlace, parsePlace, placeLabel } from './place.ts';

test('a place in the code keeps its path, also with colons, and names the side as GitHub does', () => {
    assert.equal(codePlace('app/a:b.php', 'old', 4), 'code:app/a:b.php:LEFT:4');
    assert.deepEqual(parsePlace('code:app/a:b.php:LEFT:4'), { kind: 'code', path: 'app/a:b.php', side: 'old', line: 4 });
    assert.deepEqual(parsePlace(codePlace('x.ino', 'new', 12)), { kind: 'code', path: 'x.ino', side: 'new', line: 12 });
});

test('every place has words', () => {
    assert.equal(placeLabel('code:app/Plant.php:RIGHT:18', 16), 'Plant.php, lines 16 to 18');
    assert.equal(placeLabel('code:app/Plant.php:LEFT:18', 18), 'Plant.php, line 18 of the old file');
    assert.equal(placeLabel('issue:PLANT-12:3'), 'PLANT-12');
    assert.equal(placeLabel('video:69'), 'Video at 1:09');
    assert.equal(placeLabel('pr:3'), 'PR description');
    assert.equal(placeLabel('all'), 'The whole pull request');
});

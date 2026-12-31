import assert from 'node:assert/strict';
import { test } from 'node:test';
import { addChange, applyChanges, nextChange, withKeys } from './draftChanges.ts';

const comment = (id, body, more = {}) => ({ id, place: 'code:a.php:RIGHT:1', startLine: null, body, quote: null, state: 'saved', error: null, ...more });
const draft = (more = {}) => ({ comments: [comment('one', 'First')], viewed: { 'a.php': 'viewed' }, viewedError: null, selfReview: null, ...more });
const save = (id, body, more = {}) => ({ kind: 'save', id, place: 'code:a.php:RIGHT:1', startLine: null, headSha: 'a', pageSha: 'a', body, quote: null, isKept: false, ...more });

test('changes show on top of the draft of the server until it knows them', () => {
    const shown = applyChanges(draft(), [save('one', 'Changed'), save('two', 'New'), { kind: 'viewed', paths: ['b.php'], isViewed: true }, { kind: 'viewed', paths: ['a.php'], isViewed: false }]);
    assert.deepEqual(shown.comments.map(({ id, body, state }) => [id, body, state]), [['one', 'Changed', 'saving'], ['two', 'New', 'saving']]);
    assert.deepEqual(shown.viewed, { 'b.php': 'viewed' });
});

test('a deleted comment is gone at once, and is back with the reason when that failed', () => {
    assert.deepEqual(applyChanges(draft(), [{ kind: 'delete', id: 'one' }]).comments, []);
    assert.deepEqual(applyChanges(draft(), [{ kind: 'delete', id: 'one', error: 'Refused.' }]).comments, [comment('one', 'First', { state: 'delete_failed', error: 'Refused.' })]);
});

test('the last change of a comment or a file is the only one that is sent', () => {
    let changes = [save('one', 'A'), { kind: 'viewed', paths: ['a.php', 'b.php'], isViewed: true }];
    changes = addChange(changes, save('one', 'B'));
    changes = addChange(changes, { kind: 'viewed', paths: ['a.php'], isViewed: false });
    assert.deepEqual(changes, [{ kind: 'viewed', paths: ['b.php'], isViewed: true }, save('one', 'B'), { kind: 'viewed', paths: ['a.php'], isViewed: false }]);
    assert.deepEqual(addChange([save('one', 'A')], { kind: 'delete', id: 'one' }), [{ kind: 'delete', id: 'one' }]);
});

test('a refused change does not hold up the others', () => {
    assert.equal(nextChange([save('one', 'A', { error: 'No' }), save('two', 'B')]).id, 'two');
    assert.equal(nextChange([save('one', 'A', { error: 'No' })]), null);
});

test('a comment keeps its key when another one goes and when GitHub names it', () => {
    const before = withKeys([], [comment('one', 'First'), comment('two', 'Second'), comment('three', 'Second')]);
    const after = withKeys(before, [comment('two', 'Second'), comment('PRRC_3', 'Second'), comment('PRRC_4', 'Another')]);
    assert.deepEqual(after.map(({ id, key }) => [id, key]), [['two', 'two'], ['PRRC_3', 'three'], ['PRRC_4', 'PRRC_4']]);
});

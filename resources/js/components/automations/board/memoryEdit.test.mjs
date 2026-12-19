import assert from 'node:assert/strict';
import test from 'node:test';
import { addNote, editorState, followSaved, readMemoryAnswer } from './memoryEdit.ts';

test('a saved memory is any answer of 2xx', () => {
    assert.deepEqual(readMemoryAnswer(200, {}), { kind: 'saved' });
    assert.deepEqual(readMemoryAnswer(204, null), { kind: 'saved' });
});

test('a conflict carries the version that moved on, whichever way the server nests it', () => {
    assert.deepEqual(readMemoryAnswer(409, { current: { number: 4, content: 'theirs', by: 'Sam' } }), { kind: 'conflict', current: { number: 4, content: 'theirs', by: 'Sam' } });
    assert.deepEqual(readMemoryAnswer(409, { number: 5, content: 'x', createdBy: { name: 'Priya' } }).current, { number: 5, content: 'x', by: 'Priya' });
    assert.deepEqual(readMemoryAnswer(409, { message: 'moved' }), { kind: 'conflict', current: null });
});

test('refusals say why in a sentence', () => {
    assert.deepEqual(readMemoryAnswer(422, { errors: { content: ['Too long.'] } }), { kind: 'too-long', message: 'Too long.' });
    assert.equal(readMemoryAnswer(423, {}).kind, 'locked');
    assert.deepEqual(readMemoryAnswer(500, {}), { kind: 'failed', message: 'Yak answered 500. Your text is still here.' });
    assert.deepEqual(readMemoryAnswer(500, { message: 'Server Error' }), { kind: 'failed', message: 'Server Error' });
});

test('the editor saves only a changed text within the limit, and not while locked or saving', () => {
    assert.equal(editorState('a', 'a', 10, false, false).canSave, false);
    assert.equal(editorState('ab', 'a', 10, false, false).canSave, true);
    assert.equal(editorState('ab', 'a', 1, false, false).canSave, false);
    assert.equal(editorState('ab', 'a', 10, true, false).canSave, false);
    assert.equal(editorState('ab', 'a', 10, false, true).canSave, false);
    assert.equal(editorState('ab', 'a', 10, false, false).countText, '2 of 10 characters');
});

test('a clean editor follows a newer version; a dirty one stays and says it is behind', () => {
    assert.deepEqual(followSaved('old', 'old', 'new'), { draft: 'new', isBehind: false });
    assert.deepEqual(followSaved('mine', 'old', 'new'), { draft: 'mine', isBehind: true });
    assert.deepEqual(followSaved('mine', 'old', 'old'), { draft: 'mine', isBehind: false });
    assert.deepEqual(followSaved('same', 'old', 'same'), { draft: 'same', isBehind: false });
});

test('a note becomes a bullet at the end', () => {
    assert.equal(addNote('', "Don't touch docker/"), "- Don't touch docker/\n");
    assert.equal(addNote('# Notes\n', '- keep it small'), '# Notes\n- keep it small\n');
});

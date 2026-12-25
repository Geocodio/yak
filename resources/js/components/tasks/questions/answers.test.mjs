import assert from 'node:assert/strict';
import { test } from 'node:test';
import { answerNote, emptyAnswer, hasPictures, isAnswered, noteAnchor, optionName, toggleOption, toggleOther } from './answers.ts';

const options = [{ label: 'Include them' }, { label: 'Leave them out' }];

test('a single choice replaces the one before it and closes Other', () => {
    const answer = toggleOption({ ...emptyAnswer(), choices: ['Include them'], otherOpen: true }, 'Leave them out', false);

    assert.deepEqual(answer.choices, ['Leave them out']);
    assert.equal(answer.otherOpen, false);
    assert.deepEqual(toggleOption(answer, 'Leave them out', false).choices, []);
});

test('several choices stay next to Other', () => {
    const answer = toggleOther(toggleOption(toggleOption(emptyAnswer(), 'Include them', true), 'Leave them out', true), true);

    assert.deepEqual(answer.choices, ['Include them', 'Leave them out']);
    assert.equal(answer.otherOpen, true);
});

test('an empty Other is no answer, and a note counts only on a picked option', () => {
    const other = toggleOther(emptyAnswer(), false);

    assert.equal(isAnswered({ ...other, other: '  ' }), false);
    assert.equal(isAnswered({ ...other, other: 'Ask me first' }), true);
    assert.equal(answerNote(options, { ...emptyAnswer(), noteOpen: true, note: 'Only paid ones' }), null);
    assert.equal(answerNote(options, { ...emptyAnswer(), choices: ['Include them'], noteOpen: true, note: 'Only paid ones' }), 'Only paid ones');
});

test('the note sits on the option it was opened on while that option stays picked', () => {
    const answer = { ...emptyAnswer(), choices: ['Include them', 'Leave them out'], noteOpen: true, noteOn: 'Include them' };

    assert.equal(noteAnchor(options, answer), 'Include them');
    assert.equal(noteAnchor(options, { ...answer, choices: ['Leave them out'] }), 'Leave them out');
    assert.equal(noteAnchor(options, { ...answer, noteOn: undefined }), 'Leave them out');
});

test('a label marked as recommended shows its name alone', () => {
    assert.deepEqual(optionName('Include them (Recommended)'), { name: 'Include them', isRecommended: true });
    assert.deepEqual(optionName('Include them'), { name: 'Include them', isRecommended: false });
    assert.deepEqual(optionName('(Recommended)'), { name: '(Recommended)', isRecommended: false });
});

test('a question has pictures when it or an option carries a file', () => {
    assert.equal(hasPictures([{ context: [], options: [{ attachments: [] }] }]), false);
    assert.equal(hasPictures([{ context: [{}], options: [] }]), true);
    assert.equal(hasPictures([{ context: [], options: [{ attachments: [{}] }] }]), true);
});

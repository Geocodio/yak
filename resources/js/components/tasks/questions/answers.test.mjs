import assert from 'node:assert/strict';
import { test } from 'node:test';
import { answerNote, emptyAnswer, isAnswered, toggleOption, toggleOther } from './answers.ts';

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

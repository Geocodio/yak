import assert from 'node:assert/strict';
import { test } from 'node:test';
import { addRule, lineCount, rulesLeft, SUGGESTED_RULES } from './agentsMd.ts';

test('a rule starts an empty file, continues a list, and keeps its distance from other text', () => {
    assert.equal(addRule('  \n', 'Be brief.'), '- Be brief.');
    assert.equal(addRule('# Replies\n- One\n\n', 'Be brief.'), '# Replies\n- One\n- Be brief.');
    assert.equal(addRule('# Replies', 'Be brief.'), '# Replies\n\n- Be brief.');
});

test('a rule that the file has is not suggested again', () => {
    const [first, ...others] = SUGGESTED_RULES.personal;
    assert.deepEqual(rulesLeft('personal', addRule('', first)), others);
});

test('the line count says when a file is not set up', () => {
    assert.equal(lineCount(' \n'), 'Not set up');
    assert.equal(lineCount('one'), '1 line');
    assert.equal(lineCount('one\n\ntwo\n'), '3 lines');
});

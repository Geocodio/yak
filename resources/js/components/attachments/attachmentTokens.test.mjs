import assert from 'node:assert/strict';
import { test } from 'node:test';
import { findTokens, repairTokens, stripTokens, tokenAround, tokensForInsertion } from './attachmentTokens.ts';

const refs = new Set(['Image #1', 'File #2']);

test('counts only the tokens that name an attachment of the draft', () => {
    assert.deepEqual(findTokens('See [Image #1] and [Image #9]', refs), [{ start: 4, end: 14, ref: 'Image #1' }]);
});

test('finds the token that the caret is strictly inside, not at its edges', () => {
    assert.equal(tokenAround('Hi [Image #1] there', refs, 7)?.ref, 'Image #1');
    assert.equal(tokenAround('Hi [Image #1] there', refs, 3), null);
    assert.equal(tokenAround('Hi [Image #1] there', refs, 13), null);
});

test('sets a token apart from the words around it', () => {
    assert.equal(tokensForInsertion('Before', 6, 6, ['Image #1']), ' [Image #1] ');
    assert.equal(tokensForInsertion('', 0, 0, ['Image #1', 'File #2']), '[Image #1] [File #2] ');
    assert.equal(tokensForInsertion('a ', 2, 2, ['Image #1']), '[Image #1] ');
});

test('removes a token with the space that separated it', () => {
    assert.equal(stripTokens('Before [Image #1] after', ['Image #1']), 'Before after');
    assert.equal(stripTokens('[Image #1] after', ['Image #1']), 'after');
});

test('takes the whole token when an edit clipped it', () => {
    assert.deepEqual(repairTokens('Hi [Image #1] there', 'Hi [Image #] there', refs), { value: 'Hi  there', caret: 3 });
});

test('moves text typed inside a token to just after it', () => {
    assert.deepEqual(repairTokens('Hi [Image #1] there', 'Hi [Imxage #1] there', refs), { value: 'Hi [Image #1]x there', caret: 14 });
});

test('leaves an edit that spares every token alone', () => {
    assert.equal(repairTokens('Hi [Image #1] there', 'Hi [Image #1] thereX', refs), null);
});

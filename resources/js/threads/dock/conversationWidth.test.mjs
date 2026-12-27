import assert from 'node:assert/strict';
import { test } from 'node:test';
import { conversationLimits, conversationWidthCss, fitConversation, parseConversationWidth } from './conversationWidth.ts';

test('the conversation keeps 320 px and leaves the view 400 px', () => {
    const limits = conversationLimits(1000);

    assert.deepEqual(limits, { min: 320, max: 600 });
    assert.equal(fitConversation(100, limits), 320);
    assert.equal(fitConversation(450, limits), 450);
    assert.equal(fitConversation(900, limits), 600);
});

test('both give way in the same measure where the room is too small for both', () => {
    assert.deepEqual(conversationLimits(720), { min: 320, max: 320 });
    assert.deepEqual(conversationLimits(540), { min: 240, max: 240 });
});

test('the CSS leaves room for the right rail', () => {
    assert.equal(conversationWidthCss(640, 312), 'max(min(320px, 44.4444%), min(640px, 100% - 712px))');
});

test('a stored width that makes no sense is ignored', () => {
    assert.equal(parseConversationWidth('512'), 512);

    for (const stored of [null, '', 'wide', 'NaN', 'Infinity', '-400', '12', '380.5', '999999']) {
        assert.equal(parseConversationWidth(stored), 380, String(stored));
    }
});

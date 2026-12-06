import assert from 'node:assert/strict';
import { test } from 'node:test';
import { composerModeState } from './composerMode.ts';

test('shows the switch with the multiplayer layer and starts on Ask Claude', () => {
    assert.deepEqual(composerModeState({ isLayerOn: true, mode: 'ask', disabled: false }), { hasModeSwitch: true, isComment: false });
    assert.deepEqual(composerModeState({ isLayerOn: false, mode: 'ask', disabled: false }), { hasModeSwitch: false, isComment: false });
});

test('keeps a comment a comment when the other person leaves or the socket drops', () => {
    assert.deepEqual(composerModeState({ isLayerOn: true, mode: 'comment', disabled: false }), { hasModeSwitch: true, isComment: true });
    assert.deepEqual(composerModeState({ isLayerOn: false, mode: 'comment', disabled: false }), { hasModeSwitch: true, isComment: true });
});

test('hides the switch on a composer that cannot send', () => {
    assert.deepEqual(composerModeState({ isLayerOn: true, mode: 'comment', disabled: true }), { hasModeSwitch: false, isComment: false });
});

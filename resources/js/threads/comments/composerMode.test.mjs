import assert from 'node:assert/strict';
import { test } from 'node:test';
import { composerModeState, isSeenByOthers } from './composerMode.ts';

const alone = { isLayerOn: false, isSeenByOthers: false };

test('shows the switch with the multiplayer layer and starts on Ask Yak', () => {
    assert.deepEqual(composerModeState({ ...alone, isLayerOn: true, mode: 'ask', disabled: false }), { hasModeSwitch: true, isComment: false });
    assert.deepEqual(composerModeState({ ...alone, mode: 'ask', disabled: false }), { hasModeSwitch: false, isComment: false });
});

test('shows the switch on a thread others can see before a second person has worked in it or opened it', () => {
    assert.deepEqual(composerModeState({ isLayerOn: false, isSeenByOthers: true, mode: 'ask', disabled: false }), { hasModeSwitch: true, isComment: false });
    assert.deepEqual(composerModeState({ isLayerOn: false, isSeenByOthers: true, mode: 'comment', disabled: false }), { hasModeSwitch: true, isComment: true });
});

test('keeps a comment a comment when the other person leaves or the socket drops', () => {
    assert.deepEqual(composerModeState({ ...alone, isLayerOn: true, mode: 'comment', disabled: false }), { hasModeSwitch: true, isComment: true });
    assert.deepEqual(composerModeState({ ...alone, mode: 'comment', disabled: false }), { hasModeSwitch: true, isComment: true });
});

test('hides the switch on a composer that cannot send', () => {
    assert.deepEqual(composerModeState({ isLayerOn: true, isSeenByOthers: true, mode: 'comment', disabled: true }), { hasModeSwitch: false, isComment: false });
});

test('counts team threads, shared private threads and threads of someone else as seen by others', () => {
    assert.equal(isSeenByOthers({ visibility: 'team', sharedWithCount: 0, isOwner: true }), true);
    assert.equal(isSeenByOthers({ visibility: 'private', sharedWithCount: 2, isOwner: true }), true);
    assert.equal(isSeenByOthers({ visibility: 'private', sharedWithCount: 0, isOwner: false }), true);
    assert.equal(isSeenByOthers({ visibility: 'private', sharedWithCount: 0, isOwner: true }), false);
});

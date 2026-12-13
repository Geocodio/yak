import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isFrameMessage, isPanelFrameUrl, panelFrameUrl, subThreadIdOfPanel, subThreadPanelId } from './panelFrame.ts';
import { dockHashFor, parseDockHash } from './dockState.ts';

test('a sub-thread panel id round-trips and other panels name no thread', () => {
    assert.equal(subThreadIdOfPanel(subThreadPanelId('abc-123')), 'abc-123');
    assert.equal(subThreadIdOfPanel('files'), null);
    assert.equal(subThreadIdOfPanel(null), null);
});

test('the frame address adds the query once, before any other query', () => {
    assert.equal(panelFrameUrl('/threads/abc'), '/threads/abc?panel=1');
    assert.equal(panelFrameUrl('/threads/abc?log=1'), '/threads/abc?log=1&panel=1');
    assert.equal(isPanelFrameUrl('/threads/abc?panel=1'), true);
    assert.equal(isPanelFrameUrl('/threads/abc?log=1&panel=1#x'), true);
    assert.equal(isPanelFrameUrl('/threads/abc'), false);
    assert.equal(isPanelFrameUrl('/threads/abc?panel=2'), false);
});

test('the dock hash can name a sub-thread and keeps rejecting anything unsafe', () => {
    assert.equal(parseDockHash(dockHashFor('thread:01H-x_y')), 'thread:01H-x_y');
    assert.equal(parseDockHash('#panel=thread:../etc'), null);
    assert.equal(parseDockHash('#panel=thread:'), null);
    assert.equal(parseDockHash('#panel=files'), 'files');
});

test('only a well-formed message from the frame is accepted', () => {
    assert.equal(isFrameMessage({ source: 'yak-panel-frame', type: 'close' }), true);
    assert.equal(isFrameMessage({ source: 'yak-panel-frame', type: 'thread', threadId: 'a' }), true);
    assert.equal(isFrameMessage({ source: 'yak-panel-frame', type: 'thread' }), false);
    assert.equal(isFrameMessage({ source: 'other', type: 'close' }), false);
    assert.equal(isFrameMessage('close'), false);
});

test('a page in the frame keeps the frame layout when its address lost the query', () => {
    assert.equal(isPanelFrameUrl('/threads/abc', 'yak-sub-thread'), true);
    assert.equal(isPanelFrameUrl('/threads/abc', 'another window'), false);
});

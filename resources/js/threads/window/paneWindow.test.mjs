import assert from 'node:assert/strict';
import { test } from 'node:test';
import { paneOfWindowName, pathThatLeaves } from './paneWindow.ts';

test('only the name that the app gives makes a pane window', () => {
    assert.equal(paneOfWindowName('yak-pane:preview'), 'preview');
    assert.equal(paneOfWindowName(''), null);
    assert.equal(paneOfWindowName('yak-sub-thread'), null);
    assert.equal(paneOfWindowName('yak-pane:'), null);
    assert.equal(paneOfWindowName('yak-pane:Files/x'), null);
});

test('another page of Yak leaves the window, a place on the page and another site do not', () => {
    const here = 'https://yak.test/threads/thread01#panel=files';
    assert.equal(pathThatLeaves('/threads/thread02?log=1#message-3', here), '/threads/thread02?log=1#message-3');
    assert.equal(pathThatLeaves('/', here), '/');
    assert.equal(pathThatLeaves('#message-3', here), null);
    assert.equal(pathThatLeaves('/threads/thread01?log=1', here), null);
    assert.equal(pathThatLeaves('https://github.com/a/b', here), null);
});

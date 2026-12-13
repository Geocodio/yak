import assert from 'node:assert/strict';
import { test } from 'node:test';
import { asListTab, followOpenThread } from './listTab.ts';

const base = { openThreadId: 'abc', followedThreadId: null, listTab: 'closed', currentTab: 'mine' };

test('a thread in another tab switches the list and remembers the way back', () => {
    assert.deepEqual(followOpenThread(base), { tab: 'closed', returnTo: 'mine' });
});

test('nothing changes on the tab the person already has, on the thread already followed, or without a thread', () => {
    assert.equal(followOpenThread({ ...base, currentTab: 'closed' }), null);
    assert.equal(followOpenThread({ ...base, followedThreadId: 'abc' }), null);
    assert.equal(followOpenThread({ ...base, openThreadId: null }), null);
});

test('an unknown or missing tab from the server leaves the list alone', () => {
    assert.equal(followOpenThread({ ...base, listTab: null }), null);
    assert.equal(followOpenThread({ ...base, listTab: 'nonsense' }), null);
    assert.equal(asListTab('review'), 'review');
});

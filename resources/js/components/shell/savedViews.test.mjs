import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isShowing, splitViews } from './savedViews.ts';

const view = { filter: 'everyone', sources: ['github', 'sentry'], starters: [], repos: ['acme/yak'] };

test('a view shows when the tab and every filter match, in any order', () => {
    assert.equal(isShowing(view, { ...view, sources: ['sentry', 'github'] }), true);
});

test('another tab, an extra filter or a missing one is not the view', () => {
    assert.equal(isShowing(view, { ...view, filter: 'mine' }), false);
    assert.equal(isShowing(view, { ...view, repos: ['acme/yak', 'acme/docs'] }), false);
    assert.equal(isShowing(view, { ...view, sources: ['github'] }), false);
});

test('hidden shared views leave the row and wait in the save dialog', () => {
    const shown = { id: 1, isHidden: false };
    const hidden = { id: 2, isHidden: true };

    assert.deepEqual(splitViews([shown, hidden]), { shown: [shown], hidden: [hidden] });
});

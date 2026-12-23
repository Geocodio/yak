import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isSameState, splitViews, stateOfView, viewFields } from './savedViews.ts';
import { DEFAULT_ARRANGEMENT } from './threadStates.ts';

const view = { filter: 'everyone', sources: ['github', 'sentry'], starters: [], repos: ['acme/yak'], grouping: 'repo', options: { states: ['needs_you'], subgroup: 'state', order: 'title', details: ['time'] } };
const saved = stateOfView(view, DEFAULT_ARRANGEMENT);

test('a view shows what was saved, and saving it again sends the same', () => {
    assert.deepEqual(saved.arrangement, { grouping: 'repo', subgroup: 'state', order: 'title', details: ['time'] });
    assert.deepEqual(saved.filters.states, ['needs_you']);
    const { filter, sources, repos, grouping, options } = viewFields(saved);
    assert.deepEqual({ filter, sources, repos, grouping }, { filter: 'everyone', sources: ['github', 'sentry'], repos: ['acme/yak'], grouping: 'repo' });
    assert.deepEqual(stateOfView({ ...view, options }, DEFAULT_ARRANGEMENT), saved);
});

test('the order in which filters were picked is not a change, and another filter, tab or grouping is', () => {
    assert.equal(isSameState(saved, { ...saved, filters: { ...saved.filters, sources: ['sentry', 'github'] } }), true);
    assert.equal(isSameState(saved, { ...saved, filters: { ...saved.filters, isUnread: true } }), false);
    assert.equal(isSameState(saved, { ...saved, tab: 'mine' }), false);
    assert.equal(isSameState(saved, { ...saved, arrangement: { ...saved.arrangement, subgroup: null } }), false);
});

test('a view from before it kept an arrangement takes the one the person has', () => {
    const own = { ...DEFAULT_ARRANGEMENT, grouping: 'source' };

    assert.equal(stateOfView({ ...view, grouping: null, options: null }, own).arrangement, own);
    assert.equal(stateOfView({ ...view, grouping: 'date', options: null }, own).arrangement.grouping, 'date');
});

test('hidden shared views leave the menu and wait in the save dialog', () => {
    const shown = { id: 1, isHidden: false };
    const hidden = { id: 2, isHidden: true };

    assert.deepEqual(splitViews([shown, hidden]), { shown: [shown], hidden: [hidden] });
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { holdsUnsavedText, holdsUnsavedWork, nextNewVersionAction } from './newVersion.ts';

const act = (state, event, { isHidden = false, hasMutationsInFlight = false, hasAutoReloadedRecently = false, hasUnsavedText = false } = {}) => nextNewVersionAction({ state, event, isHidden, hasMutationsInFlight, hasAutoReloadedRecently, hasUnsavedText });

test('a new version in a hidden tab reloads at once, without the card', () => {
    assert.deepEqual(act('none', 'version-changed', { isHidden: true }), { state: 'reloading', reload: 'now' });
});

test('a new version in a hidden tab waits for a save in flight', () => {
    assert.deepEqual(act('none', 'version-changed', { isHidden: true, hasMutationsInFlight: true }), { state: 'reloading', reload: 'when-idle' });
});

test('a new version in a visible tab shows the card', () => {
    assert.deepEqual(act('none', 'version-changed'), { state: 'card', reload: 'no' });
});

test('leaving the tab while the card shows reloads', () => {
    assert.deepEqual(act('card', 'hidden', { isHidden: true }), { state: 'reloading', reload: 'now' });
});

test('leaving the tab while the pill shows reloads, after a save in flight', () => {
    assert.deepEqual(act('pill', 'hidden', { isHidden: true, hasMutationsInFlight: true }), { state: 'reloading', reload: 'when-idle' });
});

test('Later folds the card into the pill', () => {
    assert.deepEqual(act('card', 'later'), { state: 'pill', reload: 'no' });
});

test('Reload on the card reloads', () => {
    assert.deepEqual(act('card', 'reload'), { state: 'reloading', reload: 'now' });
});

test('Reload on the pill reloads', () => {
    assert.deepEqual(act('pill', 'reload'), { state: 'reloading', reload: 'now' });
});

test('Reload with a save in flight waits for it', () => {
    assert.deepEqual(act('card', 'reload', { hasMutationsInFlight: true }), { state: 'reloading', reload: 'when-idle' });
});

test('nothing changes while the page reloads', () => {
    for (const event of ['version-changed', 'hidden', 'later', 'reload']) {
        assert.deepEqual(act('reloading', event, { isHidden: true }), { state: 'reloading', reload: 'no' });
    }
});

test('a second new version leaves the card and the pill as they are', () => {
    assert.deepEqual(act('card', 'version-changed'), { state: 'card', reload: 'no' });
    assert.deepEqual(act('pill', 'version-changed', { isHidden: true }), { state: 'pill', reload: 'no' });
});

test('a hidden tab with no new version does nothing', () => {
    assert.deepEqual(act('none', 'hidden', { isHidden: true }), { state: 'none', reload: 'no' });
});

test('a hidden tab that reloaded by itself in the last minute shows the card instead of reloading again', () => {
    assert.deepEqual(act('none', 'version-changed', { isHidden: true, hasAutoReloadedRecently: true }), { state: 'card', reload: 'no' });
});

test('leaving the tab within a minute of reloading by itself keeps the card and the pill', () => {
    assert.deepEqual(act('card', 'hidden', { isHidden: true, hasAutoReloadedRecently: true }), { state: 'card', reload: 'no' });
    assert.deepEqual(act('pill', 'hidden', { isHidden: true, hasAutoReloadedRecently: true }), { state: 'pill', reload: 'no' });
});

test('Reload still reloads within a minute of reloading by itself', () => {
    assert.deepEqual(act('card', 'reload', { hasAutoReloadedRecently: true }), { state: 'reloading', reload: 'now' });
});

test('a reload that has not left the page gives the pill back', () => {
    assert.deepEqual(act('reloading', 'reload-stalled'), { state: 'pill', reload: 'no' });
});

test('a stalled reload means nothing outside reloading', () => {
    assert.deepEqual(act('card', 'reload-stalled'), { state: 'card', reload: 'no' });
});

test('a hidden tab with unsaved text shows the card instead of reloading', () => {
    assert.deepEqual(act('none', 'version-changed', { isHidden: true, hasUnsavedText: true }), { state: 'card', reload: 'no' });
    assert.deepEqual(act('card', 'hidden', { isHidden: true, hasUnsavedText: true }), { state: 'card', reload: 'no' });
});

const field = (overrides) => ({ tagName: 'INPUT', type: 'text', value: '', text: '', isContentEditable: false, isInThreadComposer: false, ...overrides });

test('text in a field counts as unsaved, except in the thread composer', () => {
    assert.equal(holdsUnsavedText(field({ value: 'hello' })), true);
    assert.equal(holdsUnsavedText(field({ tagName: 'TEXTAREA', type: '', value: 'hello' })), true);
    assert.equal(holdsUnsavedText(field({ tagName: 'DIV', type: '', isContentEditable: true, text: 'hello' })), true);
    assert.equal(holdsUnsavedText(field({ type: 'search', value: 'hello' })), true);
    assert.equal(holdsUnsavedText(field({ type: 'file', value: 'C:\\fakepath\\report.csv' })), true);
    assert.equal(holdsUnsavedText(field({ value: '   ' })), false);
    assert.equal(holdsUnsavedText(field({ type: 'checkbox', value: 'on' })), false);
    assert.equal(holdsUnsavedText(field({ type: 'password', value: 'secret' })), false);
    assert.equal(holdsUnsavedText(field({ tagName: 'TEXTAREA', type: '', value: 'hello', isInThreadComposer: true })), false);
});

test('draft attachments in the thread composer count as unsaved work', () => {
    assert.equal(holdsUnsavedWork([], true), true);
    assert.equal(holdsUnsavedWork([], false), false);
    assert.equal(holdsUnsavedWork([field({ value: 'hello' })], false), true);
});

import assert from 'node:assert/strict';
import { test } from 'node:test';
import { panelLayout } from './panelLayout.ts';

const open = { isListOpen: true, isPanelOpen: true };

test('the list stays beside an open panel from 1440 px', () => {
    assert.equal(panelLayout(1440, open).list, true);
    assert.equal(panelLayout(1920, open).list, true);
    assert.equal(panelLayout(1439, open).list, false);
});

test('the right rail folds before the list does', () => {
    assert.deepEqual(panelLayout(1680, open), { list: true, rail: true, panel: true });
    assert.deepEqual(panelLayout(1500, open), { list: true, rail: false, panel: true });
    assert.deepEqual(panelLayout(1200, open), { list: false, rail: false, panel: true });
});

test('a list the person closed stays closed', () => {
    assert.equal(panelLayout(1920, { isListOpen: false, isPanelOpen: true }).list, false);
    assert.equal(panelLayout(1440, { isListOpen: false, isPanelOpen: false }).list, false);
});

test('without a panel the page keeps the list from the desktop width and the rail from 1200 px', () => {
    assert.deepEqual(panelLayout(1200, { isListOpen: true, isPanelOpen: false }), { list: true, rail: true, panel: false });
    assert.deepEqual(panelLayout(1199, { isListOpen: true, isPanelOpen: false }), { list: true, rail: false, panel: false });
    assert.deepEqual(panelLayout(820, { isListOpen: true, isPanelOpen: false }), { list: false, rail: false, panel: false });
});

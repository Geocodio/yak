import assert from 'node:assert/strict';
import { test } from 'node:test';
import { addedTitle, addButtonLabel, filterCounts, filterRepositories, progressSummary, selectionSummary, toggleAll, toggleSelection } from './addRepositories.ts';

const now = Date.parse('2026-12-15T00:00:00Z');
const repo = (name, extra = {}) => ({ id: 1, fullName: `acme/${name}`, name, description: null, defaultBranch: 'main', cloneUrl: '', private: true, language: null, pushedAt: '2026-11-01T00:00:00Z', archived: false, ...extra });
const repositories = [repo('widgets'), repo('gadgets', { description: 'Billing widgets' }), repo('old', { pushedAt: '2024-01-01T00:00:00Z' }), repo('frozen', { archived: true })];

test('Active leaves out archived and stale repositories', () => {
    assert.deepEqual(filterRepositories(repositories, 'active', '', new Set(), now).map((r) => r.name), ['widgets', 'gadgets']);
    assert.equal(filterRepositories(repositories, 'all', '', new Set(), now).length, 4);
});

test('search matches the name and the description', () => {
    assert.deepEqual(filterRepositories(repositories, 'all', 'WIDGET', new Set(), now).map((r) => r.name), ['widgets', 'gadgets']);
    assert.deepEqual(filterRepositories(repositories, 'all', 'nothing', new Set(), now), []);
});

test('Selected shows the chosen rows whatever the search says', () => {
    assert.deepEqual(filterRepositories(repositories, 'selected', 'zzz', new Set(['acme/old']), now).map((r) => r.name), ['old']);
    assert.deepEqual(filterCounts(repositories, '', new Set(['acme/old']), now), { active: 2, all: 4, selected: 1 });
});

test('selection toggles one row and all shown rows', () => {
    const one = toggleSelection(new Set(), 'acme/widgets');
    assert.deepEqual([...one], ['acme/widgets']);
    assert.equal(toggleSelection(one, 'acme/widgets').size, 0);
    const all = toggleAll(one, repositories.slice(0, 2));
    assert.equal(all.size, 2);
    assert.equal(toggleAll(all, repositories.slice(0, 2)).size, 0);
    assert.equal(toggleAll(new Set(), []).size, 0);
});

test('the summaries read as sentences', () => {
    assert.equal(selectionSummary(3, 2), '3 repositories selected · Yak checks on 2 of 3');
    assert.equal(selectionSummary(1, 1), '1 repository selected · Yak checks on 1 of 1');
    assert.match(selectionSummary(100, 100), /the most one batch can add/);
    assert.equal(addButtonLabel(1), 'Add 1 repository');
    assert.equal(addButtonLabel(4), 'Add 4 repositories');
    assert.equal(addedTitle(5), '5 repositories added');
    assert.equal(progressSummary([{ state: 'ready' }, { state: 'running' }, { state: 'waiting' }, { state: 'waiting' }]), '1 ready · 1 running · 2 waiting');
    assert.equal(progressSummary([{ state: 'failed' }]), '1 failed');
});

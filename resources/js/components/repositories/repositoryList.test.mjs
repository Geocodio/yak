import assert from 'node:assert/strict';
import { test } from 'node:test';
import { REPOSITORY_FIELDS, arrangeRepositories, repositoryOptions } from './repositoryList.ts';

const repo = (slug, extra = {}) => ({ slug, isActive: true, setupStatus: 'ready', prReviewEnabled: true, ciLabel: 'GitHub Actions', tasksTotal: 0, tasks7d: 0, ...extra });
const all = [repo('site', { tasksTotal: 5, tasks7d: 1 }), repo('app', { ciLabel: 'Drone', tasksTotal: 9 }), repo('docs', { setupStatus: 'failed', tasks7d: 4 }), repo('legacy', { isActive: false, prReviewEnabled: false })];
const field = (key) => REPOSITORY_FIELDS.find((candidate) => candidate.key === key);
const shown = ({ picks = {}, levels = [], sort = 'active' } = {}) => arrangeRepositories(all, { picks, levels, sort }).map(({ slug }) => slug);

test('values of one filter add up, and two filters both have to fit', () => {
    assert.deepEqual(shown({ picks: { setup: ['Failed'], status: [] } }), ['docs']);
    assert.deepEqual(shown({ picks: { ci: ['Drone', 'GitHub Actions'] } }), ['site', 'app', 'docs', 'legacy']);
    assert.deepEqual(shown({ picks: { ci: ['GitHub Actions'], review: ['Yak checks on'] } }), ['site', 'docs']);
});

test('each order sorts as it says, and Active first keeps the order of the server', () => {
    assert.deepEqual(shown(), ['site', 'app', 'docs', 'legacy']);
    assert.deepEqual(shown({ sort: 'name' }), ['app', 'docs', 'legacy', 'site']);
    assert.deepEqual(shown({ sort: 'tasks_total' }).slice(0, 2), ['app', 'site']);
    assert.deepEqual(shown({ sort: 'tasks_7d' }).slice(0, 2), ['docs', 'site']);
});

test('groups come before the order, the first level before the second', () => {
    assert.deepEqual(shown({ levels: [field('ci')], sort: 'name' }), ['app', 'docs', 'legacy', 'site']);
    assert.deepEqual(shown({ levels: [field('status'), field('setup')], sort: 'name' }), ['docs', 'app', 'site', 'legacy']);
});

test('a count follows the other filters and not its own', () => {
    assert.deepEqual(repositoryOptions(all, { ci: ['Drone'], status: ['Active'] }, field('ci')).map(({ label, count }) => [label, count]), [['Drone', 1], ['GitHub Actions', 2]]);
});
